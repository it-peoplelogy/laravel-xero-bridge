<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Contacts;

/**
 * A buyer's address, either as separate fields or as one box of text, in the
 * shape a Xero contact holds it.
 *
 * Nothing is split or guessed. A one-box address goes into Xero's address
 * lines exactly as typed, one line per line of text, because a guessed
 * postcode or state on a tax document is worse than an address that reads as
 * the buyer wrote it.
 */
final class BuyerAddress
{
    /** Xero keeps four address lines of up to 500 characters each. */
    private const MAX_LINES = 4;

    private const MAX_LINE = 500;

    /**
     * @param  list<string>  $lines
     */
    private function __construct(
        public readonly array $lines,
        public readonly ?string $city = null,
        public readonly ?string $region = null,
        public readonly ?string $postcode = null,
        public readonly ?string $country = null,
    ) {}

    /**
     * Separate fields, as a form with one box per part collects them.
     * $region is the state, for a Malaysian address.
     */
    public static function fields(
        ?string $line1,
        ?string $line2 = null,
        ?string $line3 = null,
        ?string $line4 = null,
        ?string $city = null,
        ?string $region = null,
        ?string $postcode = null,
        ?string $country = null,
    ): self {
        return new self(
            self::lines([$line1, $line2, $line3, $line4]),
            self::clean($city, 255),
            self::clean($region, 255),
            self::clean($postcode, 50),
            self::clean($country, 50),
        );
    }

    /**
     * One box of text, as typed. Each line of text becomes an address line;
     * blank lines are dropped, and anything past the fourth line is joined
     * onto the fourth rather than lost.
     */
    public static function text(?string $address): self
    {
        return new self(self::lines(preg_split('/\R/u', (string) $address) ?: []));
    }

    /**
     * As stored, for fromArray() to read back.
     *
     * @return array{lines: list<string>, city: ?string, region: ?string, postcode: ?string, country: ?string}
     */
    public function toArray(): array
    {
        return [
            'lines' => $this->lines,
            'city' => $this->city,
            'region' => $this->region,
            'postcode' => $this->postcode,
            'country' => $this->country,
        ];
    }

    /**
     * What toArray() wrote. Read through fields(), so a stored address is
     * cleaned by the same rules as a typed one.
     *
     * @param  array<string, mixed>  $stored
     */
    public static function fromArray(array $stored): self
    {
        $lines = array_values(array_map('strval', array_filter((array) ($stored['lines'] ?? []), 'is_scalar')));
        $text = static fn (mixed $value): ?string => is_scalar($value) ? (string) $value : null;

        return self::fields(
            $lines[0] ?? null,
            $lines[1] ?? null,
            $lines[2] ?? null,
            $lines[3] ?? null,
            $text($stored['city'] ?? null),
            $text($stored['region'] ?? null),
            $text($stored['postcode'] ?? null),
            $text($stored['country'] ?? null),
        );
    }

    /** Nothing at all was given. */
    public function isEmpty(): bool
    {
        return $this->lines === [] && $this->city === null && $this->region === null
            && $this->postcode === null && $this->country === null;
    }

    /**
     * The entry for a contact's Addresses list, or null when there is nothing
     * to write.
     *
     * @return array<string, string>|null
     */
    public function toXero(string $type = 'POBOX'): ?array
    {
        if ($this->isEmpty()) {
            return null;
        }

        $address = ['AddressType' => $type];

        foreach ($this->lines as $i => $line) {
            $address['AddressLine'.($i + 1)] = $line;
        }

        return $address + array_filter([
            'City' => $this->city,
            'Region' => $this->region,
            'PostalCode' => $this->postcode,
            'Country' => $this->country,
        ], static fn (?string $value): bool => $value !== null);
    }

    /**
     * @param  array<int, string|null>  $raw
     * @return list<string>
     */
    private static function lines(array $raw): array
    {
        $lines = array_values(array_filter(
            array_map(static fn (?string $line): string => trim((string) $line), $raw),
            static fn (string $line): bool => $line !== '',
        ));

        if (count($lines) > self::MAX_LINES) {
            $lines = [
                ...array_slice($lines, 0, self::MAX_LINES - 1),
                implode(', ', array_slice($lines, self::MAX_LINES - 1)),
            ];
        }

        return array_map(static fn (string $line): string => mb_substr($line, 0, self::MAX_LINE), $lines);
    }

    private static function clean(?string $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
