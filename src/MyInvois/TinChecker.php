<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\MyInvois;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Peoplelogy\XeroBridge\MyInvois\Models\MyInvoisValidation;
use Peoplelogy\XeroBridge\Support\Clock;
use Peoplelogy\XeroBridge\Support\Setting;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * A TIN check for a form: everything that can be known without LHDN first,
 * then LHDN, and an answer that never throws (see TinCheck).
 *
 * Reached as MyInvois::check(), which builds one of these over the client.
 *
 * ## Format first, LHDN second
 *
 * Two reasons. LHDN's validate endpoint allows 60 calls a minute per client
 * id and treats bursts as abuse. And its only "no" is a bare 404 that cannot
 * say whether the TIN or the identifier was wrong: a buyer who typed their IC
 * number into the TIN box deserves to be told that, not "LHDN does not
 * recognise these details".
 *
 * MyInvoisClient::validate() applies no TIN format at all, for fear of
 * rejecting a valid TIN with no way round it. The checks here are loose for
 * the same reason: one or two letters then 8 to 11 digits covers every
 * published prefix (IG, C, CS, D, E, F, FA, PT, TA, TC, TN, TR, TP, J, LE)
 * without listing them, so a prefix LHDN adds later still passes. What they
 * refuse is input that cannot be a TIN. MYINVOIS_CHECK_FORMAT=false turns
 * them off, and every pair goes to LHDN.
 *
 * ## General TINs
 *
 * LHDN publishes general TINs for buyers who have no TIN of their own. Each
 * goes with particular identifiers, which are checked here:
 *
 *   EI00000000010  a Malaysian individual: an NRIC, or an army number
 *   EI00000000020  a foreign buyer: a passport; a MyPR or MyKAS card, which
 *                  LHDN takes as type NRIC; or, for a foreign company, "NA"
 *                  as its registration number
 *   EI00000000040  a government body: any identifier, since LHDN publishes
 *                  no format and many have no registration number
 *
 * EI00000000030 is the foreign SUPPLIER's, for self-billed invoices, and is
 * refused for a buyer.
 *
 * A general TIN is accepted without asking LHDN unless
 * MYINVOIS_CHECK_GENERAL_TINS is on, because LHDN does not document whether
 * its validate endpoint answers for them.
 *
 * ## A confirmed TIN is not asked again
 *
 * LHDN's guidance is to validate once and keep the answer. With
 * MYINVOIS_AUDIT on, the verdict table holds it, and with
 * MYINVOIS_REUSE_VERDICT_DAYS above 0 a "yes" for the same pair, under the
 * rules LHDN applies today, on this environment, within that many days, is
 * answered without a call. Only a "yes": a "no" is usually a typo about to be
 * corrected.
 */
final class TinChecker
{
    /**
     * LHDN's general TINs a BUYER may use: what each is for, and the
     * identifier types it goes with (null for any).
     *
     * @var array<string, array{for: string, id_types: list<IdType>|null}>
     */
    public const GENERAL_TINS = [
        'EI00000000010' => ['for' => TinCheck::GENERAL_INDIVIDUAL, 'id_types' => [IdType::NRIC, IdType::ARMY]],
        'EI00000000020' => ['for' => TinCheck::GENERAL_FOREIGN, 'id_types' => [IdType::PASSPORT, IdType::NRIC, IdType::BRN]],
        'EI00000000040' => ['for' => TinCheck::GENERAL_GOVERNMENT, 'id_types' => null],
    ];

    /**
     * What a foreign company gives as its registration number with
     * EI00000000020: it has no Malaysian registration, and LHDN's guideline
     * puts NA in its place. A real SSM number means a Malaysian company, which
     * has a TIN of its own.
     */
    public const FOREIGN_COMPANY_ID = 'NA';

    /** One or two letters, then 8 to 11 digits. See the class comment for why no prefix list. */
    private const TIN_SHAPE = '/^[A-Z]{1,2}\d{8,11}$/';

    /**
     * SSM's numbers before 11 October 2019: a company's digits and check letter
     * (1234567-X), a business's two-letter prefix (AS0123456-X) or nine digits
     * (001234567-K), an LLP's (LLP0012345-LGN). Every SSM entity was given a
     * 12-digit number then, and LHDN's guideline asks for the new one only.
     */
    private const OLD_SSM_SHAPE = '/^(?:[A-Z]{2}|LLP)?\d{1,9}-?[A-Z]{1,3}$/';

    /** SSM's entity types in a new number: 01 local company to 06 professional LLP. */
    private const SSM_ENTITY_TYPES = [1, 6];

    /**
     * A new number starts with the year of INCORPORATION, not of 2019, so a
     * century-old company's starts with its century. 1800 is room, not a fact.
     */
    private const SSM_EARLIEST_YEAR = 1800;

    /** Off for a deliberate "what does LHDN say?" check. */
    private bool $shortcuts = true;

    public function __construct(
        private readonly MyInvoisClient $client,
        private readonly MyInvoisConfig $config,
        private readonly ?MyInvoisAudit $audit,
        private readonly LoggerInterface $logger,
    ) {}

    /**
     * The same check, but every pair that passes the format checks is put to
     * LHDN: no stored verdict is reused, and general TINs are asked too.
     *
     * For a diagnostic command whose point is to find out what LHDN says --
     * whether the credentials work, whether a general TIN validates -- and
     * which would prove nothing by answering from stored records.
     */
    public function withoutShortcuts(): self
    {
        $clone = clone $this;
        $clone->shortcuts = false;

        return $clone;
    }

    public function check(string $tin, IdType|string $idType, string $idValue): TinCheck
    {
        $tin = self::normaliseTin($tin);

        try {
            $type = IdType::coerce($idType);
        } catch (MyInvoisException) {
            return $this->invalid(TinCheck::ID_FORMAT, 'The identifier type must be one of '.implode(', ', IdType::values()).'.', $tin, $idValue);
        }

        $idValue = $type->normalise($idValue);
        $format = $this->checksFormat();

        if ($format && preg_match(self::TIN_SHAPE, $tin) !== 1) {
            return $this->invalid(
                TinCheck::TIN_FORMAT,
                'The TIN is not shaped like a Malaysian TIN: one or two letters (IG for an individual, C for a '
                .'company), then 8 to 11 digits.',
                $tin,
                $idValue,
            );
        }

        if (isset(self::GENERAL_TINS[$tin])) {
            return $this->checkGeneral($tin, $type, $idValue, $format);
        }

        if ($format && str_starts_with($tin, 'EI')) {
            return $this->invalid(
                TinCheck::GENERAL_TIN_NOT_BUYER,
                "{$tin} is not one of LHDN's general TINs for a buyer (EI00000000010, EI00000000020, "
                .'EI00000000040). EI00000000030 is the foreign supplier\'s, for self-billed invoices.',
                $tin,
                $idValue,
            );
        }

        if ($format) {
            // The type is wrong before the value is: a company buyer who picked
            // NRIC is told to pick BRN, not that their IC number is malformed.
            if (self::prefix($tin) === 'C' && $type->isPersonal()) {
                return $this->invalid(
                    TinCheck::ID_MISMATCH,
                    'A company\'s TIN (C...) pairs only with its business registration number, not an NRIC, '
                    .'passport or army number.',
                    $tin,
                    $idValue,
                );
            }

            if (($problem = self::idProblem($type, $idValue)) !== null) {
                return $this->invalid($problem, self::idProblemMessage($problem, $type, $idValue), $tin, $idValue);
            }
        }

        return $this->ask($tin, $type, $idValue);
    }

    /** The TIN as LHDN wants it: capitals, no spaces or hyphens. */
    public static function normaliseTin(string $tin): string
    {
        return strtoupper((string) preg_replace('/[\s\x{00A0}\-]+/u', '', $tin));
    }

    private function checksFormat(): bool
    {
        return $this->settings()->checkFormat();
    }

    /** Read on every check, so a test or a long-running worker that changes config sees it. */
    private function settings(): TinCheckerSettings
    {
        $raw = $this->config->get('tin_checker');

        return TinCheckerSettings::fromConfig(is_array($raw) ? $raw : []);
    }

    private function checkGeneral(string $tin, IdType $type, string $idValue, bool $format): TinCheck
    {
        ['for' => $for, 'id_types' => $fits] = self::GENERAL_TINS[$tin];

        if ($fits !== null && ! in_array($type, $fits, true)) {
            return $this->invalid(TinCheck::GENERAL_TIN_MISMATCH, sprintf(
                '%s is LHDN\'s general TIN for %s and goes with %s, not %s.',
                $tin,
                str_replace('_', ' ', $for),
                implode(' or ', array_map(static fn (IdType $fit): string => $fit->value, $fits)),
                $type->value,
            ), $tin, $idValue);
        }

        // A foreign company with ...020 gives NA, never an SSM number. Checked
        // before the SSM rule, which would refuse it.
        $foreignCompany = $tin === 'EI00000000020' && $type === IdType::BRN;

        $problem = match (true) {
            $idValue === '' => TinCheck::ID_FORMAT,
            $foreignCompany => $idValue === self::FOREIGN_COMPANY_ID ? null : TinCheck::ID_FORMAT,
            $fits === null, ! $format => null,
            default => self::idProblem($type, $idValue),
        };

        if ($problem !== null) {
            return $this->invalid($problem, $foreignCompany
                ? 'A company outside Malaysia gives NA as its registration number with EI00000000020.'
                : self::idProblemMessage($problem, $type, $idValue), $tin, $idValue);
        }

        if ($this->shortcuts && ! $this->settings()->checkGeneralTins()) {
            return new TinCheck(
                TinCheck::GENERAL,
                $for,
                "{$tin} is LHDN's general TIN for ".str_replace('_', ' ', $for).'; accepted without asking LHDN '
                .'(MYINVOIS_CHECK_GENERAL_TINS is off).',
                null,
                $tin,
                $idValue,
            );
        }

        $answer = $this->ask($tin, $type, $idValue);

        // Still GENERAL when LHDN says yes: whoever confirmed it, the buyer
        // used a general TIN, and the caller may need to say so.
        return $answer->status === TinCheck::VALID
            ? new TinCheck(TinCheck::GENERAL, $for, $answer->message, $answer->checkedAt, $tin, $idValue)
            : $answer;
    }

    private function ask(string $tin, IdType $type, string $idValue): TinCheck
    {
        // validate() runs the same check; asked here first so "off" and "not
        // set up" are told apart, and so a stored verdict is never served on
        // an environment that has switched MyInvois off.
        try {
            $this->config->assertUsable();
        } catch (MyInvoisException $e) {
            if (! $this->config->enabled()) {
                // Not logged: it is the state of every environment until the
                // credentials are issued, and a warning per check is noise.
                return new TinCheck(
                    TinCheck::UNAVAILABLE,
                    TinCheck::DISABLED,
                    'MyInvois is off on this environment (MYINVOIS_ENABLED=false), so LHDN was not asked.',
                    null,
                    $tin,
                    $idValue,
                );
            }

            return $this->unavailable(TinCheck::NOT_CONFIGURED, $e->getMessage(), $tin, $idValue);
        }

        if (($confirmedAt = $this->reusableVerdict($tin, $type, $idValue)) !== null) {
            return new TinCheck(
                TinCheck::VALID,
                null,
                'LHDN confirmed this TIN and identifier on '.$confirmedAt->toDateString().'; that answer was '
                .'reused rather than asked again (MYINVOIS_REUSE_VERDICT_DAYS).',
                $confirmedAt,
                $tin,
                $idValue,
            );
        }

        try {
            $matched = $this->client->validate($tin, $type, $idValue);
        } catch (MyInvoisException $e) {
            return $this->fromLhdnFailure($e, $tin, $idValue);
        } catch (ConnectionException $e) {
            // Not a MyInvoisException: a connection failure arrives as
            // Laravel's own, so catching only the package's would let a
            // timeout escape.
            return $this->fromConnectionFailure($e, $tin, $idValue);
        } catch (Throwable $e) {
            // This method never throws for LHDN. Only the class is kept: an
            // HTTP client's message quotes the URL, which holds the TIN and
            // the identifier.
            return $this->unavailable(
                TinCheck::LHDN_ERROR,
                'The TIN check failed unexpectedly ('.$e::class.').',
                $tin,
                $idValue,
                ['error' => $e::class],
            );
        }

        $now = Clock::now();

        return $matched
            ? new TinCheck(TinCheck::VALID, null, 'LHDN confirmed the TIN belongs to that identifier.', $now, $tin, $idValue)
            : new TinCheck(
                TinCheck::INVALID,
                TinCheck::NOT_MATCHED,
                'LHDN holds no such TIN paired with that identifier. Either may be the wrong one; LHDN does not '
                .'say which.',
                $now,
                $tin,
                $idValue,
            );
    }

    /**
     * When LHDN said yes to this exact pair recently enough to take as still
     * true, or null to ask again.
     *
     * The subject hash is the audit's own, keyed on the application key and
     * the environment's base URL, so a sandbox answer is never served on
     * production.
     */
    private function reusableVerdict(string $tin, IdType $type, string $idValue): ?CarbonImmutable
    {
        $days = $this->settings()->reuseVerdictDays();

        if (! $this->shortcuts || $days === 0 || $this->audit === null
            || ! Setting::bool($this->config->get('audit.enabled'), false)) {
            return null;
        }

        try {
            $verdict = MyInvoisValidation::query()
                ->where('subject_hash', $this->audit->subjectHash($tin, $type, $idValue))
                ->first();
        } catch (Throwable) {
            // No table yet, or the database is down: ask LHDN instead.
            return null;
        }

        if ($verdict === null
            || ! $verdict->verdict
            || $verdict->isStale(MyInvoisAudit::CURRENT_RULES_VERSION)
            || $verdict->environment !== $this->config->environment()) {
            return null;
        }

        $checkedAt = $verdict->last_checked_at;

        return $checkedAt->greaterThanOrEqualTo(Clock::now()->subDays($days)) ? $checkedAt : null;
    }

    private function fromLhdnFailure(MyInvoisException $e, string $tin, string $idValue): TinCheck
    {
        $context = $e->context();

        // LHDN refused the credentials, or they are not entitled to the API.
        // Nothing about the buyer; a person fixes the setting or the portal
        // registration, and retrying will not.
        if ($e->isConfigurationProblem()) {
            $message = $e->getMessage();

            if (! str_contains($message, 'MYINVOIS_CLIENT_ID')) {
                $message .= ' Check MYINVOIS_CLIENT_ID, MYINVOIS_CLIENT_SECRET and MYINVOIS_ENVIRONMENT, and the ERP '
                    .'registration in the MyInvois portal.';
            }

            return $this->unavailable(TinCheck::CREDENTIALS_REJECTED, $message, $tin, $idValue, $context);
        }

        if ($e->statusCode() === 429) {
            return $this->unavailable(
                TinCheck::RATE_LIMITED,
                'LHDN\'s rate limit was reached (60 checks a minute per client id)'
                .($e->retryAfter() !== null ? "; it asks for {$e->retryAfter()}s." : '.'),
                $tin,
                $idValue,
                $context,
            );
        }

        // A 400 means LHDN found the input malformed. When it names the field,
        // that is the buyer's to correct; logged, because it means the format
        // checks let something through. Naming no field, it is as likely the
        // request as the input, so it is not pinned on the buyer.
        if ($e->statusCode() === 400) {
            $reason = match (strtolower((string) $e->propertyName())) {
                'tin' => TinCheck::TIN_FORMAT,
                'idtype', 'idvalue' => TinCheck::ID_FORMAT,
                default => null,
            };

            if ($reason !== null) {
                $this->logger->warning(
                    'MyInvois TIN check: LHDN refused as malformed a value the format checks passed.',
                    ['reason' => $reason] + $context,
                );

                return $this->invalid(
                    $reason,
                    'LHDN refused the '.($reason === TinCheck::TIN_FORMAT ? 'TIN' : 'identifier').' as malformed.',
                    $tin,
                    $idValue,
                );
            }
        }

        return $this->unavailable(TinCheck::LHDN_ERROR, $e->getMessage(), $tin, $idValue, $context);
    }

    private function fromConnectionFailure(ConnectionException $e, string $tin, string $idValue): TinCheck
    {
        // The exception's own text is read for cURL's error number and never
        // passed on: it ends with the URL, which holds the TIN in its path and
        // the identifier in its query string.
        $curl = preg_match('/cURL error (\d+)/', $e->getMessage(), $m) === 1 ? (int) $m[1] : null;

        $message = match ($curl) {
            28 => sprintf(
                'LHDN did not answer in time (MYINVOIS_HTTP_TIMEOUT is %ds, MYINVOIS_HTTP_CONNECT_TIMEOUT %ds).',
                $this->config->timeout(),
                $this->config->connectTimeout(),
            ),
            60, 77 => 'LHDN\'s TLS certificate could not be verified: php.ini\'s curl.cainfo and openssl.cafile '
                .'must point at a current cacert.pem.',
            default => 'LHDN could not be reached.',
        };

        return $this->unavailable(TinCheck::UNREACHABLE, $message, $tin, $idValue, ['error' => 'connection', 'curl' => $curl]);
    }

    /** @param  array<string, mixed>  $context */
    private function unavailable(string $reason, string $message, string $tin, string $idValue, array $context = []): TinCheck
    {
        // Never the TIN or the identifier: a person's are personal data, and a
        // log is the last place to keep them.
        $this->logger->warning('MyInvois TIN check: LHDN could not be asked.', ['reason' => $reason] + $context);

        return new TinCheck(TinCheck::UNAVAILABLE, $reason, $message, null, $tin, $idValue);
    }

    private function invalid(string $reason, string $message, string $tin, string $idValue): TinCheck
    {
        return new TinCheck(TinCheck::INVALID, $reason, $message, null, $tin, $idValue);
    }

    private static function prefix(string $tin): string
    {
        return preg_match('/^[A-Z]+/', $tin, $m) === 1 ? $m[0] : '';
    }

    /** A format reason for an identifier that cannot be right, or null to put it to LHDN. */
    private static function idProblem(IdType $type, string $idValue): ?string
    {
        if ($idValue === '') {
            return TinCheck::ID_FORMAT;
        }

        return match ($type) {
            IdType::NRIC => self::isNric($idValue) ? null : TinCheck::ID_FORMAT,
            IdType::BRN => self::brnProblem($idValue),
            // At least one digit: a passport or service number with none is a
            // name in the wrong box.
            IdType::PASSPORT => preg_match('/^(?=.*\d)[A-Z0-9]{5,20}$/', $idValue) === 1 ? null : TinCheck::ID_FORMAT,
            IdType::ARMY => preg_match('/^(?=.*\d)[A-Z0-9]{3,20}$/', $idValue) === 1 ? null : TinCheck::ID_FORMAT,
        };
    }

    /**
     * Twelve digits, the first six a date that exists. The century is not in
     * the number, so 29 February passes if either century had one.
     *
     * The place-of-birth digits are not checked: the code table has gaps that
     * are easy to get wrong, and refusing a real IC costs more than one LHDN
     * call.
     */
    private static function isNric(string $value): bool
    {
        if (preg_match('/^(\d{2})(\d{2})(\d{2})\d{6}$/', $value, $m) !== 1) {
            return false;
        }

        [$yy, $mm, $dd] = [(int) $m[1], (int) $m[2], (int) $m[3]];

        return checkdate($mm, $dd, 1900 + $yy) || checkdate($mm, $dd, 2000 + $yy);
    }

    private static function brnProblem(string $value): ?string
    {
        if (preg_match('/^(\d{4})(\d{2})\d{6}$/', $value, $m) === 1) {
            $year = (int) $m[1];
            $entity = (int) $m[2];

            // Kuala Lumpur's year, not the server's: SSM numbers its year by
            // the Malaysian calendar, and for eight hours every New Year's Eve
            // a server on UTC is still in the old one.
            $thisYear = (int) Clock::now()->setTimezone('Asia/Kuala_Lumpur')->format('Y');

            return $year >= self::SSM_EARLIEST_YEAR && $year <= $thisYear
                && $entity >= self::SSM_ENTITY_TYPES[0] && $entity <= self::SSM_ENTITY_TYPES[1]
                ? null
                : TinCheck::ID_FORMAT;
        }

        if (preg_match(self::OLD_SSM_SHAPE, $value) === 1) {
            return TinCheck::BRN_OLD_FORMAT;
        }

        // Not SSM's: a society, cooperative or other registry's number, whose
        // formats LHDN does not publish. Only plainly broken input is refused.
        return preg_match('/^[A-Z0-9][A-Z0-9\-\/.]{1,39}$/', $value) === 1 ? null : TinCheck::ID_FORMAT;
    }

    private static function idProblemMessage(string $reason, IdType $type, string $idValue): string
    {
        if ($reason === TinCheck::BRN_OLD_FORMAT) {
            return 'This is an SSM number in the format used before October 2019. LHDN pairs the TIN with the new '
                .'12-digit number, which SSM e-Search finds from the old one.';
        }

        if ($idValue === '') {
            return "The {$type->value} is blank.";
        }

        return match ($type) {
            IdType::NRIC => 'An NRIC is 12 digits, the first six the holder\'s date of birth (YYMMDD).',
            IdType::BRN => 'An SSM business registration number is 12 digits: the year of registration, the '
                .'entity type (01 to 06), then six digits.',
            IdType::PASSPORT => 'A passport number is 5 to 20 letters and digits.',
            IdType::ARMY => 'An army number is 3 to 20 letters and digits.',
        };
    }
}
