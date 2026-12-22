<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Contacts;

use Peoplelogy\XeroBridge\Support\Setting;

/**
 * How buyer details become a Xero contact: the `contacts` block of
 * config/xero-bridge.php, read so that every setting has a default.
 *
 * A key the host left out, left blank or set to something not listed here
 * takes its default. `xero-bridge:status` shows which settings are on their
 * default, which is how a mistyped value is found.
 */
final class ContactSettings
{
    /** On a name Xero already holds: "Name (email)", then "Name (2)", "Name (3)"... */
    public const CLASH_EMAIL = 'email';

    /** On a name Xero already holds: "Name (2)", "Name (3)"... */
    public const CLASH_NUMBER = 'number';

    /** On a name Xero already holds: Xero's own error, as before this existed. */
    public const CLASH_OFF = 'off';

    /** An individual's ID number goes in Business registration number, its type in front. */
    public const PERSONAL_ID_COMPANY_NUMBER = 'company_number';

    /** An individual's ID number is not written to the contact. */
    public const PERSONAL_ID_NONE = 'none';

    /** Ways a buyer's existing contact may be found, tried in the order configured. */
    public const MATCHERS = ['code', 'email', 'name'];

    /** The contact code is the BRN for a company and a keyed hash of the ID for a person. */
    public const CODE_ID = 'id';

    /** No contact code is written or looked up. */
    public const CODE_NONE = 'none';

    public const DEFAULTS = [
        'name_clash' => self::CLASH_EMAIL,
        'name_clash_max' => 9,
        'personal_id' => self::PERSONAL_ID_COMPANY_NUMBER,
        'sst_field' => null,
        'address_type' => 'POBOX',
        'match' => 'code,email',
        'code' => self::CODE_ID,
        'fill_blanks' => true,
        'replace_verified' => true,
        'replace_others' => false,
        'group' => null,
    ];

    /** The env key behind each setting, for messages and the status command. */
    public const ENV = [
        'name_clash' => 'XERO_CONTACT_NAME_CLASH',
        'name_clash_max' => 'XERO_CONTACT_NAME_CLASH_MAX',
        'personal_id' => 'XERO_CONTACT_PERSONAL_ID',
        'sst_field' => 'XERO_CONTACT_SST_FIELD',
        'address_type' => 'XERO_CONTACT_ADDRESS_TYPE',
        'match' => 'XERO_CONTACT_MATCH',
        'code' => 'XERO_CONTACT_CODE',
        'fill_blanks' => 'XERO_CONTACT_FILL_BLANKS',
        'replace_verified' => 'XERO_CONTACT_REPLACE_VERIFIED',
        'replace_others' => 'XERO_CONTACT_REPLACE_OTHERS',
        'group' => 'XERO_CONTACT_GROUP',
    ];

    /**
     * Contact properties the SST setting may never point at, because the
     * buyer's other details already go there or Xero manages them. Naming one
     * would overwrite the name, TIN or registration number with the SST number.
     */
    private const RESERVED = ['contactid', 'name', 'emailaddress', 'taxnumber', 'companynumber', 'firstname',
        'lastname', 'phones', 'addresses', 'contactpersons', 'contactstatus', 'contactgroups', 'isarchived'];

    /** @param  array<string, mixed>  $raw */
    private function __construct(private readonly array $raw) {}

    /** @param  array<string, mixed>|null  $raw  the `contacts` config block; read from config when null */
    public static function fromConfig(?array $raw = null): self
    {
        $raw ??= config('xero-bridge.contacts');

        return new self(is_array($raw) ? $raw : []);
    }

    public function nameClash(): string
    {
        return Setting::choice(
            $this->raw['name_clash'] ?? null,
            [self::CLASH_EMAIL, self::CLASH_NUMBER, self::CLASH_OFF],
            self::DEFAULTS['name_clash'],
        );
    }

    /** The highest number tried: "Name (2)" up to "Name (max)". Each try is one call to Xero. */
    public function nameClashMax(): int
    {
        return Setting::int($this->raw['name_clash_max'] ?? null, self::DEFAULTS['name_clash_max'], 2, 50);
    }

    public function personalId(): string
    {
        return Setting::choice(
            $this->raw['personal_id'] ?? null,
            [self::PERSONAL_ID_COMPANY_NUMBER, self::PERSONAL_ID_NONE],
            self::DEFAULTS['personal_id'],
        );
    }

    /** The top-level contact property the SST number goes to, or null for none. */
    public function sstField(): ?string
    {
        $field = Setting::string($this->raw['sst_field'] ?? null, null);

        if ($field === null || in_array(strtolower($field), [...self::RESERVED, 'none'], true)
            || preg_match('/^[A-Za-z][A-Za-z0-9]*$/', $field) !== 1) {
            return self::DEFAULTS['sst_field'];
        }

        return $field;
    }

    public function addressType(): string
    {
        return strtoupper(Setting::choice($this->raw['address_type'] ?? null, ['pobox', 'street'], 'pobox'));
    }

    /**
     * How a buyer's existing contact is looked for, in order: any of code,
     * email and name. Unknown words are dropped; nothing left means the
     * default. A name alone matches whoever else shares it, so it is only
     * used when configured.
     *
     * @return list<string>
     */
    public function match(): array
    {
        $order = $this->readMatch($this->raw['match'] ?? null);

        return $order === [] ? explode(',', self::DEFAULTS['match']) : $order;
    }

    /** id or none. */
    public function code(): string
    {
        return Setting::choice($this->raw['code'] ?? null, [self::CODE_ID, self::CODE_NONE], self::DEFAULTS['code']);
    }

    /**
     * The contact code for these details, or null: the BRN as LHDN writes it
     * for a company, and for a person a keyed hash of their ID type and
     * number, so the code finds them again without holding the number.
     *
     * Keyed with XERO_CONTACT_CODE_KEY, or a key derived from APP_KEY when
     * that is not set. Change the key and every person's code changes with
     * it: they are found by email instead, and get a new code.
     */
    public function codeFor(BuyerDetails $buyer): ?string
    {
        if ($this->code() === self::CODE_NONE || $buyer->idType === null || trim((string) $buyer->idValue) === '') {
            return null;
        }

        $number = $buyer->idType->normalise((string) $buyer->idValue);

        if (! $buyer->idType->isPersonal()) {
            return mb_substr($number, 0, 50);
        }

        $key = Setting::string($this->raw['code_key'] ?? null, null)
            ?? hash_hmac('sha256', 'laravel-xero-bridge contact code', (string) config('app.key'));

        return 'ID-'.substr(hash_hmac('sha256', $buyer->idType->value.':'.$number, $key), 0, 24);
    }

    /** Fill a contact's empty fields from the buyer's details. */
    public function fillBlanks(): bool
    {
        return Setting::bool($this->raw['fill_blanks'] ?? null, self::DEFAULTS['fill_blanks']);
    }

    /** Replace a contact's TIN and BRN or ID number when MyInvois has just confirmed the new pair. */
    public function replaceVerified(): bool
    {
        return Setting::bool($this->raw['replace_verified'] ?? null, self::DEFAULTS['replace_verified']);
    }

    /** Replace the rest (email, phone, address, names) when they differ. Off, a difference is reported. */
    public function replaceOthers(): bool
    {
        return Setting::bool($this->raw['replace_others'] ?? null, self::DEFAULTS['replace_others']);
    }

    /** The contact group every buyer's contact joins, or null for none. */
    public function group(): ?string
    {
        $group = Setting::string($this->raw['group'] ?? null, null);

        return $group === null || strtolower($group) === 'none' || str_contains($group, '"') ? null : $group;
    }

    /** @return list<string> */
    private function readMatch(mixed $value): array
    {
        if (! is_string($value)) {
            return [];
        }

        $words = array_map(static fn (string $w): string => strtolower(trim($w)), explode(',', $value));

        return array_values(array_unique(array_intersect($words, self::MATCHERS)));
    }

    /**
     * Each setting as it stands, for the status command and the test
     * console. `state` is `default` when the host set nothing, `set` when its
     * value is in use, and `not_understood` when it set something this
     * package does not recognise and the default is in use instead.
     *
     * @return array<string, array{env: string, value: mixed, default: mixed, state: string, accepts: string}>
     */
    public function describe(): array
    {
        $raw = fn (string $key): mixed => $this->raw[$key] ?? null;

        return [
            'name_clash' => Setting::row(
                self::ENV['name_clash'],
                $raw('name_clash'),
                Setting::readsAsChoice($raw('name_clash'), [self::CLASH_EMAIL, self::CLASH_NUMBER, self::CLASH_OFF]),
                $this->nameClash(),
                self::DEFAULTS['name_clash'],
                'email, number or off',
            ),
            'name_clash_max' => Setting::row(
                self::ENV['name_clash_max'],
                $raw('name_clash_max'),
                Setting::readsAsInt($raw('name_clash_max')),
                $this->nameClashMax(),
                self::DEFAULTS['name_clash_max'],
                'a whole number, kept between 2 and 50',
            ),
            'personal_id' => Setting::row(
                self::ENV['personal_id'],
                $raw('personal_id'),
                Setting::readsAsChoice(
                    $raw('personal_id'),
                    [self::PERSONAL_ID_COMPANY_NUMBER, self::PERSONAL_ID_NONE],
                ),
                $this->personalId(),
                self::DEFAULTS['personal_id'],
                'company_number or none',
            ),
            'sst_field' => Setting::row(
                self::ENV['sst_field'],
                $raw('sst_field'),
                Setting::readsAsChoice($raw('sst_field'), ['none']) || $this->sstField() !== null,
                $this->sstField(),
                self::DEFAULTS['sst_field'],
                'the name of a contact property that holds nothing else of the buyer\'s, or none',
            ),
            'address_type' => Setting::row(
                self::ENV['address_type'],
                $raw('address_type'),
                Setting::readsAsChoice($raw('address_type'), ['pobox', 'street']),
                $this->addressType(),
                self::DEFAULTS['address_type'],
                'POBOX or STREET',
            ),
            'match' => Setting::row(
                self::ENV['match'],
                $raw('match'),
                $this->readMatch($raw('match')) !== [],
                implode(',', $this->match()),
                self::DEFAULTS['match'],
                'code, email and name in the order to try them, separated by commas',
            ),
            'code' => Setting::row(
                self::ENV['code'],
                $raw('code'),
                Setting::readsAsChoice($raw('code'), [self::CODE_ID, self::CODE_NONE]),
                $this->code(),
                self::DEFAULTS['code'],
                'id or none',
            ),
            'fill_blanks' => $this->boolRow('fill_blanks', $this->fillBlanks()),
            'replace_verified' => $this->boolRow('replace_verified', $this->replaceVerified()),
            'replace_others' => $this->boolRow('replace_others', $this->replaceOthers()),
            'group' => Setting::row(
                self::ENV['group'],
                $raw('group'),
                $this->group() !== null || Setting::readsAsChoice($raw('group'), ['none']),
                $this->group(),
                self::DEFAULTS['group'],
                'a contact group name without double quotes, or none',
            ),
        ];
    }

    /** @return array{env: string, value: mixed, default: mixed, state: string, accepts: string} */
    private function boolRow(string $key, bool $value): array
    {
        return Setting::row(
            self::ENV[$key],
            $this->raw[$key] ?? null,
            Setting::readsAsBool($this->raw[$key] ?? null),
            $value,
            self::DEFAULTS[$key],
            'true or false',
        );
    }
}
