<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\EInvoice;

use Peoplelogy\XeroBridge\Support\Setting;

/**
 * The `einvoice` block of config/myinvois.php: the window, the after-payment
 * switch, the enquiry line, and how a TIN LHDN could not check is retried.
 *
 * The same rules as every other setting here: a key left out, left blank or
 * set to something not listed takes its default, and a number is kept inside
 * its limits. describe() gives each one as it stands, for a host to show.
 */
final class EInvoiceSettings
{
    public const MONTH_END = 'month_end';

    public const HOURS = 'hours';

    public const EARLIER = 'earlier';

    public const WINDOWS = [self::MONTH_END, self::HOURS, self::EARLIER];

    public const DEFAULTS = [
        'window' => self::MONTH_END,
        'window_hours' => 24,
        'timezone' => 'Asia/Kuala_Lumpur',
        'request_after_payment' => false,
        'enquiry_email' => null,
        'proceed_when_unavailable' => true,
        'hold_unverified' => true,
        'approve_when_verified' => true,
        'retry_every_minutes' => 15,
        'finance_email' => null,
    ];

    /** The env key behind each setting, for messages and describe(). */
    public const ENV = [
        'window' => 'EINVOICE_WINDOW',
        'window_hours' => 'EINVOICE_WINDOW_HOURS',
        'timezone' => 'EINVOICE_TIMEZONE',
        'request_after_payment' => 'EINVOICE_REQUEST_AFTER_PAYMENT',
        'enquiry_email' => 'EINVOICE_ENQUIRY_EMAIL',
        'proceed_when_unavailable' => 'EINVOICE_PROCEED_WHEN_UNAVAILABLE',
        'hold_unverified' => 'EINVOICE_HOLD_UNVERIFIED',
        'approve_when_verified' => 'EINVOICE_APPROVE_WHEN_VERIFIED',
        'retry_every_minutes' => 'EINVOICE_RETRY_EVERY_MINUTES',
        'finance_email' => 'EINVOICE_FINANCE_EMAIL',
    ];

    /** A month of 31 days: longer than any calendar month, so `earlier` still means something. */
    public const MAX_WINDOW_HOURS = 744;

    public const MIN_RETRY_MINUTES = 5;

    public const MAX_RETRY_MINUTES = 1440;

    /** @param  array<string, mixed>  $raw */
    private function __construct(private readonly array $raw) {}

    /** @param  array<string, mixed>|null  $raw  the `einvoice` config block; read from config when null */
    public static function fromConfig(?array $raw = null): self
    {
        $raw ??= config('myinvois.einvoice');

        return new self(is_array($raw) ? $raw : []);
    }

    /** month_end, hours or earlier. */
    public function window(): string
    {
        return Setting::choice($this->raw('window'), self::WINDOWS, self::DEFAULTS['window']);
    }

    public function windowHours(): int
    {
        return Setting::int($this->raw('window_hours'), self::DEFAULTS['window_hours'], 1, self::MAX_WINDOW_HOURS);
    }

    public function timezone(): string
    {
        $value = $this->raw('timezone');

        return self::readsAsTimezone($value) ? trim((string) $value) : self::DEFAULTS['timezone'];
    }

    public function requestAfterPayment(): bool
    {
        return Setting::bool($this->raw('request_after_payment'), self::DEFAULTS['request_after_payment']);
    }

    /** One address, or null for no enquiry line. */
    public function enquiryEmail(): ?string
    {
        $value = $this->raw('enquiry_email');

        return self::readsAsEmail($value) ? trim((string) $value) : null;
    }

    public function proceedWhenUnavailable(): bool
    {
        return Setting::bool($this->raw('proceed_when_unavailable'), self::DEFAULTS['proceed_when_unavailable']);
    }

    public function holdUnverified(): bool
    {
        return Setting::bool($this->raw('hold_unverified'), self::DEFAULTS['hold_unverified']);
    }

    public function approveWhenVerified(): bool
    {
        return Setting::bool($this->raw('approve_when_verified'), self::DEFAULTS['approve_when_verified']);
    }

    public function retryEveryMinutes(): int
    {
        return Setting::int(
            $this->raw('retry_every_minutes'),
            self::DEFAULTS['retry_every_minutes'],
            self::MIN_RETRY_MINUTES,
            self::MAX_RETRY_MINUTES,
        );
    }

    /**
     * Every usable address in the comma-separated list. One mistyped address
     * drops only itself, never the others.
     *
     * @return list<string>
     */
    public function financeEmails(): array
    {
        $value = $this->raw('finance_email');

        if (Setting::isUnset($value) || ! is_string($value)) {
            return [];
        }

        $emails = array_map('trim', explode(',', $value));

        return array_values(array_filter($emails, static fn (string $e): bool => self::readsAsEmail($e)));
    }

    /**
     * Each setting as it stands: env key, value in use, default, state and
     * what it takes. An email is shown as set or not, never echoed.
     *
     * @return array<string, array{env: string, value: mixed, default: mixed, state: string, accepts: string}>
     */
    public function describe(): array
    {
        $bool = fn (string $key, bool $value): array => Setting::row(
            self::ENV[$key],
            $this->raw($key),
            Setting::readsAsBool($this->raw($key)),
            $value,
            self::DEFAULTS[$key],
            'true or false',
        );

        $finance = $this->raw('finance_email');

        return [
            'window' => Setting::row(
                self::ENV['window'],
                $this->raw('window'),
                Setting::readsAsChoice($this->raw('window'), self::WINDOWS),
                $this->window(),
                self::DEFAULTS['window'],
                implode(', ', array_slice(self::WINDOWS, 0, -1)).' or '.self::EARLIER,
            ),
            'window_hours' => Setting::row(
                self::ENV['window_hours'],
                $this->raw('window_hours'),
                Setting::readsAsInt($this->raw('window_hours')),
                $this->windowHours(),
                self::DEFAULTS['window_hours'],
                'a whole number of hours, kept between 1 and '.self::MAX_WINDOW_HOURS,
            ),
            'timezone' => Setting::row(
                self::ENV['timezone'],
                $this->raw('timezone'),
                self::readsAsTimezone($this->raw('timezone')),
                $this->timezone(),
                self::DEFAULTS['timezone'],
                'a timezone name such as Asia/Kuala_Lumpur',
            ),
            'request_after_payment' => $bool('request_after_payment', $this->requestAfterPayment()),
            'enquiry_email' => Setting::row(
                self::ENV['enquiry_email'],
                $this->raw('enquiry_email'),
                self::readsAsEmail($this->raw('enquiry_email')),
                $this->enquiryEmail() === null ? 'not set' : 'set',
                'not set',
                'one email address, or nothing for no enquiry line',
            ),
            'proceed_when_unavailable' => $bool('proceed_when_unavailable', $this->proceedWhenUnavailable()),
            'hold_unverified' => $bool('hold_unverified', $this->holdUnverified()),
            'approve_when_verified' => $bool('approve_when_verified', $this->approveWhenVerified()),
            'retry_every_minutes' => Setting::row(
                self::ENV['retry_every_minutes'],
                $this->raw('retry_every_minutes'),
                Setting::readsAsInt($this->raw('retry_every_minutes')),
                $this->retryEveryMinutes(),
                self::DEFAULTS['retry_every_minutes'],
                'a whole number of minutes, kept between '.self::MIN_RETRY_MINUTES.' and '.self::MAX_RETRY_MINUTES,
            ),
            'finance_email' => Setting::row(
                self::ENV['finance_email'],
                $finance,
                Setting::isUnset($finance) || (is_string($finance) && $this->financeEmails() !== []),
                $this->financeEmails() === [] ? 'not set' : count($this->financeEmails()).' address(es)',
                'not set',
                'email addresses separated by commas, or nothing',
            ),
        ];
    }

    /**
     * Settings that were understood and still say something worth a second
     * look as the environment stands.
     *
     * @return list<string>
     */
    public function notes(): array
    {
        $notes = [];

        if (! $this->requestAfterPayment() && $this->enquiryEmail() === null) {
            $notes[] = self::ENV['request_after_payment'].' is off and '.self::ENV['enquiry_email'].' is not set, '
                .'so a buyer who said no before paying is told neither how to ask later nor where to write.';
        }

        if ($this->window() === self::MONTH_END && ! Setting::isUnset($this->raw('window_hours'))) {
            $notes[] = self::ENV['window_hours'].' has no effect while '.self::ENV['window'].' is month_end.';
        }

        return $notes;
    }

    private function raw(string $key): mixed
    {
        return $this->raw[$key] ?? null;
    }

    private static function readsAsTimezone(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '' && in_array(trim($value), timezone_identifiers_list(), true);
    }

    private static function readsAsEmail(mixed $value): bool
    {
        return is_string($value) && filter_var(trim($value), FILTER_VALIDATE_EMAIL) !== false;
    }
}
