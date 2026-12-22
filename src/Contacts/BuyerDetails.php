<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Contacts;

use InvalidArgumentException;
use Peoplelogy\XeroBridge\MyInvois\IdType;
use Peoplelogy\XeroBridge\MyInvois\TinChecker;

/**
 * Who an invoice is for, as an application holds it, and the Xero contact
 * fields that come from it.
 *
 *     $buyer = new BuyerDetails(
 *         name: 'Contoh Sdn. Bhd.',
 *         email: 'accounts@contoh.example',
 *         tin: 'C12345678090',
 *         idType: IdType::BRN,
 *         idValue: '202001012345',
 *         address: BuyerAddress::text("12 Jalan Contoh\n47301 Petaling Jaya\nSelangor"),
 *     );
 *
 *     XeroBridge::contacts()->createForBuyer($buyer);
 *
 * ## Where each detail goes, and why there
 *
 * An e-invoicing app that submits Xero invoices to LHDN reads the buyer from
 * the invoice's contact, so every application has to put the same detail in
 * the same field. Doing it here once is the point of this class.
 *
 *   TIN            TaxNumber ("Tax ID number")
 *   BRN            CompanyNumber ("Business registration number"), as it is
 *   NRIC, passport CompanyNumber with the type in front -- NRIC900101145678 --
 *   or army no.    so it cannot be mistaken for a 12-digit BRN. Switched by
 *                  XERO_CONTACT_PERSONAL_ID; `none` keeps it out of Xero.
 *   SST number     the contact property XERO_CONTACT_SST_FIELD names; Xero has
 *                  no field of its own for it, so nowhere by default
 *   address        the POSTAL address (XERO_CONTACT_ADDRESS_TYPE), which is the
 *                  one Xero prints on an invoice
 *   phone          the DEFAULT phone
 *
 * The TIN and the identifier are normalised as MyInvois::check() sends them
 * (capitals, no spaces; no hyphens in an NRIC), so what is in Xero is what
 * LHDN checked.
 *
 * ## The name
 *
 * Collapsed to single spaces, trimmed and cut at 255 characters, because Xero
 * refuses a name with repeated spaces, a leading or trailing one, or more than
 * 255 characters. It is the buyer's name as it
 * should appear on the invoice: never decorated here. A suffix for a name
 * Xero already holds is added by Contacts::createForBuyer(), only when Xero
 * refuses the plain one.
 */
final class BuyerDetails
{
    /** Xero's limit on the identifiers and the phone number. */
    private const MAX_NUMBER = 50;

    public readonly string $name;

    public readonly ?IdType $idType;

    /**
     * @param  array<string, mixed>  $extra  any other Xero contact fields, e.g.
     *                                       ContactNumber or DefaultCurrency. The
     *                                       buyer's own details win over a key
     *                                       repeated here.
     */
    public function __construct(
        string $name,
        public readonly ?string $email = null,
        public readonly ?string $phone = null,
        public readonly ?string $tin = null,
        IdType|string|null $idType = null,
        public readonly ?string $idValue = null,
        public readonly ?string $sstNumber = null,
        public readonly ?BuyerAddress $address = null,
        public readonly ?string $firstName = null,
        public readonly ?string $lastName = null,
        public readonly array $extra = [],
    ) {
        // Xero refuses a name over 255 characters. Cut, not refused: a form
        // that let a longer one through should not cost the buyer their
        // invoice. rtrim, because a cut can end on a space.
        $this->name = rtrim(mb_substr(trim((string) preg_replace('/\s+/u', ' ', $name)), 0, 255));

        if ($this->name === '') {
            throw new InvalidArgumentException('A buyer needs a name.');
        }

        $this->idType = $idType === null || $idType === '' ? null : IdType::coerce($idType);
    }

    /**
     * A copy with more Xero contact fields. A key given here replaces the
     * same key in the copy's extra fields; the buyer's own details still win
     * over both, as toContact() says.
     *
     * @param  array<string, mixed>  $extra
     */
    public function with(array $extra): self
    {
        return new self(
            name: $this->name,
            email: $this->email,
            phone: $this->phone,
            tin: $this->tin,
            idType: $this->idType,
            idValue: $this->idValue,
            sstNumber: $this->sstNumber,
            address: $this->address,
            firstName: $this->firstName,
            lastName: $this->lastName,
            extra: $extra + $this->extra,
        );
    }

    /**
     * Everything given, as stored by an e-invoice choice and read back by
     * fromArray(). It holds the ID number, so it is personal data: the choice
     * keeps it encrypted, and it belongs nowhere else.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'tin' => $this->tin,
            'id_type' => $this->idType?->value,
            'id_value' => $this->idValue,
            'sst_number' => $this->sstNumber,
            'address' => $this->address?->toArray(),
            'first_name' => $this->firstName,
            'last_name' => $this->lastName,
            'extra' => $this->extra,
        ];
    }

    /** @param  array<string, mixed>  $stored  what toArray() wrote */
    public static function fromArray(array $stored): self
    {
        $text = static fn (string $key): ?string => is_scalar($stored[$key] ?? null) ? (string) $stored[$key] : null;

        return new self(
            name: (string) ($text('name') ?? ''),
            email: $text('email'),
            phone: $text('phone'),
            tin: $text('tin'),
            idType: $text('id_type'),
            idValue: $text('id_value'),
            sstNumber: $text('sst_number'),
            address: is_array($stored['address'] ?? null) ? BuyerAddress::fromArray($stored['address']) : null,
            firstName: $text('first_name'),
            lastName: $text('last_name'),
            extra: is_array($stored['extra'] ?? null) ? $stored['extra'] : [],
        );
    }

    /**
     * The Xero contact fields for these details, WITHOUT the name: the name is
     * decided by createForBuyer() and never changed by updateForBuyer().
     *
     * Only what is known is included, so an update never blanks a field the
     * caller did not mention.
     *
     * @return array<string, mixed>
     */
    public function toContact(?ContactSettings $settings = null): array
    {
        $settings ??= ContactSettings::fromConfig();

        $fields = array_filter([
            'EmailAddress' => self::clean($this->email, 255),
            'FirstName' => self::clean($this->firstName, 255),
            'LastName' => self::clean($this->lastName, 255),
            'TaxNumber' => self::clean($this->tin === null ? null : TinChecker::normaliseTin($this->tin), self::MAX_NUMBER),
            'CompanyNumber' => $this->companyNumber($settings),
        ], static fn (?string $value): bool => $value !== null);

        $sst = self::clean($this->sstNumber, self::MAX_NUMBER);

        if ($sst !== null && ($field = $settings->sstField()) !== null) {
            $fields[$field] = $sst;
        }

        if (($phone = self::clean($this->phone, self::MAX_NUMBER)) !== null) {
            $fields['Phones'] = [['PhoneType' => 'DEFAULT', 'PhoneNumber' => $phone]];
        }

        if (($address = $this->address?->toXero($settings->addressType())) !== null) {
            $fields['Addresses'] = [$address];
        }

        // Left operand wins: a repeated key in $extra never overrides the
        // buyer's own details.
        return $fields + $this->extra;
    }

    private function companyNumber(ContactSettings $settings): ?string
    {
        $value = $this->idType === null ? '' : $this->idType->normalise((string) $this->idValue);

        if ($this->idType === null || $value === '') {
            return null;
        }

        if ($this->idType === IdType::BRN) {
            return self::clean($value, self::MAX_NUMBER);
        }

        return $settings->personalId() === ContactSettings::PERSONAL_ID_COMPANY_NUMBER
            ? self::clean($this->idType->value.$value, self::MAX_NUMBER)
            : null;
    }

    private static function clean(?string $value, int $max): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $max);
    }
}
