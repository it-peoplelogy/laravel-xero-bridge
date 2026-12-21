<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\MyInvois;

use Carbon\CarbonImmutable;

/**
 * What MyInvoisClient::check() found about a TIN and its identifier.
 *
 * validate() answers one question with a boolean and throws when it cannot.
 * A form needs more than that: whether the buyer typed something that can
 * never be a TIN (tell them now, without spending one of LHDN's 60 requests a
 * minute), whether they used one of LHDN's general TINs, and whether LHDN
 * simply could not be asked -- which is not the buyer's fault and should not
 * be shown to them as a refusal.
 *
 * `status` is what callers branch on. `reason` is a stable code, never
 * renamed, for wording in any language. `message` is English for logs and
 * admin notes; it never contains the TIN or the identifier.
 */
final class TinCheck
{
    /** LHDN confirmed the TIN belongs to that identifier. */
    public const VALID = 'valid';

    /** LHDN said no, or the input cannot be a TIN or identifier. `reason` says which. */
    public const INVALID = 'invalid';

    /** One of LHDN's general TINs a buyer may use, paired with an identifier it takes. */
    public const GENERAL = 'general';

    /** LHDN could not be asked: switched off, not set up, rate-limited or unreachable. */
    public const UNAVAILABLE = 'unavailable';

    // INVALID reasons.

    /** Not shaped like a Malaysian TIN: one or two letters, then 8 to 11 digits. */
    public const TIN_FORMAT = 'tin_format';

    /** The identifier is blank or not shaped like its type. */
    public const ID_FORMAT = 'id_format';

    /** An SSM number in the format used before October 2019; LHDN pairs the new 12-digit one. */
    public const BRN_OLD_FORMAT = 'brn_old_format';

    /** A company's TIN (C...) with an NRIC, passport or army number. */
    public const ID_MISMATCH = 'id_mismatch';

    /** A general TIN with an identifier type it does not take. */
    public const GENERAL_TIN_MISMATCH = 'general_tin_mismatch';

    /** EI... but not one of the general TINs a buyer may use. */
    public const GENERAL_TIN_NOT_BUYER = 'general_tin_not_buyer';

    /** LHDN holds no such pair. Its answer does not say whether the TIN or the identifier is wrong. */
    public const NOT_MATCHED = 'not_matched';

    // UNAVAILABLE reasons.

    /** MYINVOIS_ENABLED is off. */
    public const DISABLED = 'disabled';

    /** A credential is blank or a placeholder, or the environment is not sandbox/production. */
    public const NOT_CONFIGURED = 'not_configured';

    /** LHDN refused the client id and secret, or they are not entitled to the API. */
    public const CREDENTIALS_REJECTED = 'credentials_rejected';

    /** LHDN's rate limit: 60 checks a minute per client id. */
    public const RATE_LIMITED = 'rate_limited';

    /** No answer: a timeout, DNS, the network, a TLS certificate. */
    public const UNREACHABLE = 'unreachable';

    /** LHDN answered with a failure, or something unexpected went wrong here. */
    public const LHDN_ERROR = 'lhdn_error';

    // GENERAL reasons: what the general TIN is for.

    public const GENERAL_INDIVIDUAL = 'individual_nric_only';

    public const GENERAL_FOREIGN = 'foreign_buyer';

    public const GENERAL_GOVERNMENT = 'government';

    /**
     * @param  string  $tin  the TIN as checked (normalised), so a caller stores
     *                       what LHDN saw rather than what was typed
     * @param  string  $idValue  the identifier as checked (normalised)
     * @param  CarbonImmutable|null  $checkedAt  when LHDN gave the answer this rests
     *                                           on; null when LHDN was not asked
     */
    public function __construct(
        public readonly string $status,
        public readonly ?string $reason = null,
        public readonly string $message = '',
        public readonly ?CarbonImmutable $checkedAt = null,
        public readonly string $tin = '',
        public readonly string $idValue = '',
    ) {}

    /** Valid or general: an e-invoice may be issued on this TIN. */
    public function accepted(): bool
    {
        return in_array($this->status, [self::VALID, self::GENERAL], true);
    }

    /** LHDN could not be asked, so the same check may succeed later. */
    public function retryable(): bool
    {
        return $this->status === self::UNAVAILABLE
            && in_array($this->reason, [self::RATE_LIMITED, self::UNREACHABLE, self::LHDN_ERROR], true);
    }

    /** @return array{status: string, reason: string|null, message: string, checked_at: string|null} */
    public function toArray(): array
    {
        // Without the TIN and the identifier: this is what goes into logs,
        // notes and API responses, and a person's identifiers are personal data.
        return [
            'status' => $this->status,
            'reason' => $this->reason,
            'message' => $this->message,
            'checked_at' => $this->checkedAt?->toIso8601String(),
        ];
    }
}
