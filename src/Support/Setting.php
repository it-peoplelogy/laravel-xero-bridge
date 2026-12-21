<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Support;

/**
 * Reads one setting the host application may have left out, left blank or
 * mistyped, and always answers with something usable.
 *
 * The config files hand these the RAW env() value on purpose, with no cast
 * and no default. A cast in the config file is where blanks go wrong:
 * `(bool) env('X')` turns the literal "false" into true, `(int) env('X')`
 * turns a blank into 0, and `env('X', 'default')` keeps a blank line
 * (`X=`) as an empty string instead of the default. Reading the raw value
 * here means a missing key, a blank value and a value this package does not
 * recognise all take the same path: the documented default.
 *
 * Nothing here throws. A mistyped switch must never take a site down; the
 * status command reports which settings are on their default, which is how a
 * mistake is found.
 */
final class Setting
{
    /** The host set nothing: the default is in use. */
    public const DEFAULT = 'default';

    /** The host's value is in use. */
    public const SET = 'set';

    /** The host set something this package does not recognise: the default is in use instead. */
    public const NOT_UNDERSTOOD = 'not_understood';

    /** True for a value the host left out or blank: the default applies. */
    public static function isUnset(mixed $value): bool
    {
        return $value === null || (is_string($value) && trim($value) === '');
    }

    public static function bool(mixed $value, bool $default): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (self::isUnset($value)) {
            return $default;
        }

        if (is_int($value)) {
            return match ($value) {
                0 => false,
                1 => true,
                default => $default,
            };
        }

        if (! is_string($value)) {
            return $default;
        }

        // true/false, 1/0, on/off, yes/no -- and nothing else counts.
        return filter_var(trim($value), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    /** A whole number, kept between $min and $max; anything else is the default. */
    public static function int(mixed $value, int $default, int $min, int $max): int
    {
        if (is_string($value)) {
            $value = trim($value);
        }

        if (is_int($value)) {
            $number = $value;
        } elseif (is_string($value) && preg_match('/^-?\d+$/', $value) === 1) {
            $number = (int) $value;
        } else {
            return $default;
        }

        return max($min, min($max, $number));
    }

    /**
     * One of a fixed list, compared without regard to case or surrounding
     * spaces; anything else is the default.
     *
     * @param  list<string>  $allowed  lower-case
     */
    public static function choice(mixed $value, array $allowed, string $default): string
    {
        if (! is_string($value)) {
            return $default;
        }

        $candidate = strtolower(trim($value));

        return in_array($candidate, $allowed, true) ? $candidate : $default;
    }

    /** A trimmed string, or the default when there is none. */
    public static function string(mixed $value, ?string $default): ?string
    {
        if (! is_string($value) && ! is_int($value)) {
            return $default;
        }

        $value = trim((string) $value);

        return $value === '' ? $default : $value;
    }

    /*
    | Whether the readers above would READ a value rather than fall back to
    | their default. Kept beside them so "understood" can never drift from
    | what is actually used: a status line that calls a value understood
    | while the reader ignores it would hide exactly the typo it exists to
    | show.
    */

    public static function readsAsBool(mixed $value): bool
    {
        return match (true) {
            is_bool($value) => true,
            is_int($value) => $value === 0 || $value === 1,
            is_string($value) => trim($value) !== ''
                && filter_var(trim($value), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) !== null,
            default => false,
        };
    }

    public static function readsAsInt(mixed $value): bool
    {
        return is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', trim($value)) === 1);
    }

    /** @param  list<string>  $allowed  lower-case */
    public static function readsAsChoice(mixed $value, array $allowed): bool
    {
        return is_string($value) && in_array(strtolower(trim($value)), $allowed, true);
    }

    /**
     * One setting as `xero-bridge:status` and the test console show it.
     *
     * @param  string  $accepts  what the setting takes, in words, for the warning on a value that was not understood
     * @return array{env: string, value: mixed, default: mixed, state: string, accepts: string}
     */
    public static function row(
        string $env,
        mixed $raw,
        bool $understood,
        mixed $value,
        mixed $default,
        string $accepts,
    ): array {
        return [
            'env' => $env,
            'value' => $value,
            'default' => $default,
            'state' => match (true) {
                self::isUnset($raw) => self::DEFAULT,
                $understood => self::SET,
                default => self::NOT_UNDERSTOOD,
            },
            'accepts' => $accepts,
        ];
    }

    /**
     * The warning for a setting that was not understood, or null.
     *
     * The value itself is not repeated: it is in the host's own .env, and a
     * status report is pasted into tickets and chat where a value typed into
     * the wrong variable -- a key, say -- should not follow it.
     *
     * @param  array{env: string, value: mixed, default: mixed, state: string, accepts: string}  $row
     */
    public static function warning(array $row): ?string
    {
        if ($row['state'] !== self::NOT_UNDERSTOOD) {
            return null;
        }

        return sprintf(
            '%s is set to something this package does not recognise, so its default (%s) is in use. It takes %s.',
            $row['env'],
            self::show($row['default']),
            $row['accepts'],
        );
    }

    /** A setting's value in words: true, false, a number, or "none". */
    public static function show(mixed $value): string
    {
        return match (true) {
            $value === null => 'none',
            is_bool($value) => $value ? 'true' : 'false',
            is_scalar($value) => (string) $value,
            default => get_debug_type($value),
        };
    }
}
