<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\MyInvois;

use Peoplelogy\XeroBridge\Support\Setting;

/**
 * What TinChecker asks LHDN and what it decides alone: the `tin_checker`
 * block of config/myinvois.php, read so that every setting has a default.
 *
 * The same rules as the contact settings: a key the host left out, left
 * blank or set to something not listed here takes its default. Unlike them
 * they are not in `xero-bridge:status`, which never mentions MyInvois so a
 * module most installs leave off can never turn a Xero health check red;
 * describe() and inert() give a host what it needs to show them itself.
 */
final class TinCheckerSettings
{
    public const DEFAULTS = [
        'check_format' => true,
        'check_general_tins' => false,
        'reuse_verdict_days' => 0,
    ];

    /** The env key behind each setting, for messages and the status command. */
    public const ENV = [
        'check_format' => 'MYINVOIS_CHECK_FORMAT',
        'check_general_tins' => 'MYINVOIS_CHECK_GENERAL_TINS',
        'reuse_verdict_days' => 'MYINVOIS_REUSE_VERDICT_DAYS',
    ];

    /** Ten years. Past that a "yes" says more about the record than about the buyer. */
    public const MAX_REUSE_DAYS = 3650;

    /** @param  array<string, mixed>  $raw */
    private function __construct(private readonly array $raw) {}

    /** @param  array<string, mixed>|null  $raw  the `tin_checker` config block; read from config when null */
    public static function fromConfig(?array $raw = null): self
    {
        $raw ??= config('myinvois.tin_checker');

        return new self(is_array($raw) ? $raw : []);
    }

    /** Refuse what cannot be a TIN or an identifier before spending one of LHDN's requests on it. */
    public function checkFormat(): bool
    {
        return Setting::bool($this->raw['check_format'] ?? null, self::DEFAULTS['check_format']);
    }

    /** Ask LHDN about its own general TINs too, rather than accepting them when the identifier fits. */
    public function checkGeneralTins(): bool
    {
        return Setting::bool($this->raw['check_general_tins'] ?? null, self::DEFAULTS['check_general_tins']);
    }

    /**
     * Days a "yes" is reused for the same pair, as configured. Reuse also
     * needs the verdict record (MYINVOIS_AUDIT): without it this is inert,
     * which inert() says.
     */
    public function reuseVerdictDays(): int
    {
        return Setting::int(
            $this->raw['reuse_verdict_days'] ?? null,
            self::DEFAULTS['reuse_verdict_days'],
            0,
            self::MAX_REUSE_DAYS,
        );
    }

    /**
     * Each setting as it stands, in the same shape as the contact settings'
     * describe(): env key, value in use, default, state and what it takes.
     *
     * @return array<string, array{env: string, value: mixed, default: mixed, state: string, accepts: string}>
     */
    public function describe(): array
    {
        $raw = fn (string $key): mixed => $this->raw[$key] ?? null;

        return [
            'check_format' => Setting::row(
                self::ENV['check_format'],
                $raw('check_format'),
                Setting::readsAsBool($raw('check_format')),
                $this->checkFormat(),
                self::DEFAULTS['check_format'],
                'true or false',
            ),
            'check_general_tins' => Setting::row(
                self::ENV['check_general_tins'],
                $raw('check_general_tins'),
                Setting::readsAsBool($raw('check_general_tins')),
                $this->checkGeneralTins(),
                self::DEFAULTS['check_general_tins'],
                'true or false',
            ),
            'reuse_verdict_days' => Setting::row(
                self::ENV['reuse_verdict_days'],
                $raw('reuse_verdict_days'),
                Setting::readsAsInt($raw('reuse_verdict_days')),
                $this->reuseVerdictDays(),
                self::DEFAULTS['reuse_verdict_days'],
                'a whole number of days, kept between 0 and '.self::MAX_REUSE_DAYS,
            ),
        ];
    }

    /**
     * Settings that were understood and still do nothing, as the environment
     * stands. Worth showing as a note rather than a fault: nothing is wrong
     * with the answers, every check simply asks LHDN, which is the default.
     *
     * @return list<string>
     */
    public function inert(bool $auditEnabled): array
    {
        $days = $this->reuseVerdictDays();

        if ($days === 0 || $auditEnabled) {
            return [];
        }

        return [
            self::ENV['reuse_verdict_days']."={$days} has no effect while MYINVOIS_AUDIT is off: a verdict "
            .'is reused from that record, so every TIN check asks LHDN.',
        ];
    }
}
