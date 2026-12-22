<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\MyInvois;

/**
 * The identifier a TIN is validated against.
 *
 * LHDN publishes a CLOSED allow-list for this parameter, so the type system
 * enforces it and an unknown value never costs a request against a 60-per-
 * minute budget.
 *
 * Note the deliberate asymmetry with the TIN itself, which is NOT validated
 * anywhere in this package. LHDN publishes no TIN format at all: the parameter
 * table types it as "Number" while its own example, C25845632020, is not one.
 * Malaysian TINs carry letter prefixes that vary by taxpayer class, so any
 * regex invented here would eventually reject a valid TIN and there would be
 * no way for the caller to override it. The allow-list is enforced because it
 * is published; the TIN is passed through untouched because it is not.
 */
enum IdType: string
{
    case NRIC = 'NRIC';

    case PASSPORT = 'PASSPORT';

    case BRN = 'BRN';

    case ARMY = 'ARMY';

    /**
     * Accept a case or its string name, so callers can pass whatever they hold.
     *
     * Case-insensitive because the value arrives from a form, a spreadsheet
     * import or a database column at least as often as from a constant, and
     * "brn" failing where "BRN" succeeds is a support ticket rather than a
     * safety feature. The wire value is always the canonical uppercase form.
     */
    public static function coerce(self|string $value): self
    {
        if ($value instanceof self) {
            return $value;
        }

        $candidate = strtoupper(trim($value));

        return self::tryFrom($candidate) ?? throw MyInvoisException::unknownIdType($value);
    }

    /** Human wording, for a console dropdown or a validation message. */
    public function label(): string
    {
        return match ($this) {
            self::NRIC => 'NRIC (Malaysian identity card)',
            self::PASSPORT => 'Passport number',
            self::BRN => 'Business registration number (SSM)',
            self::ARMY => 'Army number',
        };
    }

    /**
     * Whether the number identifies a person rather than a business, so is
     * personal data: kept out of logs and shown masked.
     */
    public function isPersonal(): bool
    {
        return $this !== self::BRN;
    }

    /**
     * The identifier as LHDN wants it: capitals, no spaces, and no hyphens --
     * except in a BRN that is not a new 12-digit SSM number, where a hyphen is
     * part of an old SSM number or another registry's (PPM-001-10-14032013).
     *
     * An NRIC typed as on the card (770625-01-5324) becomes 770625015324,
     * which is how LHDN's own example writes it.
     */
    public function normalise(string $value): string
    {
        $value = strtoupper((string) preg_replace('/[\s\x{00A0}]+/u', '', $value));
        $unhyphenated = str_replace('-', '', $value);

        if ($this === self::BRN && preg_match('/^\d{12}$/', $unhyphenated) !== 1) {
            return $value;
        }

        return $unhyphenated;
    }

    /**
     * The number as any screen, email or export may show it: a BRN whole,
     * because a company's registration is public, and a personal number
     * masked.
     */
    public function display(string $value): string
    {
        return $this->isPersonal() ? self::mask($value) : $this->normalise($value);
    }

    /**
     * "••••5678": a fixed run of four dots and the last $showLast characters,
     * never one dot per character, because the length of a number is itself a
     * clue to what it is. A value no longer than what would be shown is all
     * dots. $showLast is kept between 0 and 6.
     */
    public static function mask(string $value, int $showLast = 4): string
    {
        $showLast = max(0, min(6, $showLast));
        $clean = (string) preg_replace('/[\s\x{00A0}-]+/u', '', trim($value));

        if ($showLast === 0 || mb_strlen($clean) <= $showLast) {
            return '••••';
        }

        return '••••'.mb_substr($clean, -$showLast);
    }

    /** @return list<string> */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
