<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\EInvoice;

use Peoplelogy\XeroBridge\Support\Setting;

/**
 * Which of LHDN's classification codes a line takes: the `classification`
 * block of the `einvoice` settings in config/myinvois.php.
 *
 * A map and nothing more. Where the code goes on the way to LHDN depends on
 * the app that submits the e-invoice, and until that is known a value
 * written to Xero is one more thing to undo. An app reads the code here and
 * puts it wherever its own e-invoicing route reads it.
 *
 * A code is three digits, as LHDN's code list writes them. Anything else --
 * "22", "Others" -- is not used, and the default stands in for it.
 */
final class Classification
{
    public const DEFAULTS = [
        'default' => '022',
        'consolidated' => '004',
    ];

    public const ENV = [
        'default' => 'EINVOICE_CLASSIFICATION_DEFAULT',
        'consolidated' => 'EINVOICE_CLASSIFICATION_CONSOLIDATED',
        'items' => 'EINVOICE_CLASSIFICATION_ITEMS',
    ];

    /** @param  array<string, mixed>  $raw */
    private function __construct(private readonly array $raw) {}

    /** @param  array<string, mixed>|null  $raw  defaults to config('myinvois.einvoice.classification') */
    public static function fromConfig(?array $raw = null): self
    {
        $raw ??= config('myinvois.einvoice.classification');

        return new self(is_array($raw) ? $raw : []);
    }

    /** The code for an item not in the map. */
    public function default(): string
    {
        return self::code($this->raw['default'] ?? null) ?? self::DEFAULTS['default'];
    }

    /** The code for the monthly consolidated e-invoice. */
    public function consolidated(): string
    {
        return self::code($this->raw['consolidated'] ?? null) ?? self::DEFAULTS['consolidated'];
    }

    /**
     * The code for a line with this item code: the map's, or the default.
     * Item codes are matched without regard to case or surrounding spaces,
     * as a person typing the map would expect.
     */
    public function forItem(?string $itemCode): string
    {
        $key = strtoupper(trim((string) $itemCode));

        return $key === '' ? $this->default() : ($this->items()[$key] ?? $this->default());
    }

    /**
     * The map as understood: upper-cased item code => code. An entry with no
     * item code or no usable code is left out.
     *
     * @return array<string, string>
     */
    public function items(): array
    {
        $map = [];

        foreach ($this->entries() as [$item, $code]) {
            if ($item !== '' && ($code = self::code($code)) !== null) {
                $map[$item] = $code;
            }
        }

        return $map;
    }

    /**
     * Each setting as it stands, in the shape every settings class here
     * gives: env key, value in use, default, and whether it was understood.
     *
     * @return array<string, array{env: string, value: mixed, default: mixed, state: string, accepts: string}>
     */
    public function describe(): array
    {
        $entries = $this->entries();
        $items = $this->raw['items'] ?? null;

        return [
            'default' => Setting::row(
                self::ENV['default'],
                $this->raw['default'] ?? null,
                self::code($this->raw['default'] ?? null) !== null,
                $this->default(),
                self::DEFAULTS['default'],
                'a three-digit code from LHDN\'s classification list, such as 022',
            ),
            'consolidated' => Setting::row(
                self::ENV['consolidated'],
                $this->raw['consolidated'] ?? null,
                self::code($this->raw['consolidated'] ?? null) !== null,
                $this->consolidated(),
                self::DEFAULTS['consolidated'],
                'a three-digit code from LHDN\'s classification list, such as 004',
            ),
            'items' => Setting::row(
                self::ENV['items'],
                $items === [] ? null : $items,
                $entries !== [] && count($this->items()) === count($entries),
                count($this->items()).' item(s)',
                'none',
                'item code=code pairs separated by commas, such as WORKSHOP=010,BOOK=022',
            ),
        ];
    }

    /**
     * The map as given, before any check: from an array, or from the env's
     * "A=010,B=022" form.
     *
     * @return list<array{0: string, 1: mixed}>
     */
    private function entries(): array
    {
        $items = $this->raw['items'] ?? null;
        $entries = [];

        if (is_array($items)) {
            foreach ($items as $item => $code) {
                $entries[] = [strtoupper(trim((string) $item)), $code];
            }

            return $entries;
        }

        if (! is_string($items) || trim($items) === '') {
            return [];
        }

        foreach (explode(',', $items) as $pair) {
            if (trim($pair) === '') {
                continue;
            }

            [$item, $code] = array_pad(explode('=', $pair, 2), 2, null);
            $entries[] = [strtoupper(trim((string) $item)), $code];
        }

        return $entries;
    }

    private static function code(mixed $value): ?string
    {
        $value = is_scalar($value) ? trim((string) $value) : '';

        return preg_match('/^\d{3}$/', $value) === 1 ? $value : null;
    }
}
