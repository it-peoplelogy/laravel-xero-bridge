<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Resources;

use InvalidArgumentException;
use Peoplelogy\XeroBridge\Contacts\BuyerDetails;
use Peoplelogy\XeroBridge\Contacts\ContactSettings;
use Peoplelogy\XeroBridge\Contacts\ContactSync;
use Peoplelogy\XeroBridge\Exceptions\XeroBridgeException;
use Peoplelogy\XeroBridge\Exceptions\XeroValidationException;
use Peoplelogy\XeroBridge\MyInvois\IdType;
use Peoplelogy\XeroBridge\Resources\Concerns\HasHistory;
use Throwable;

class Contacts extends Resource
{
    use HasHistory;

    protected function endpoint(): string
    {
        return 'Contacts';
    }

    /** @return array<string, mixed>|null */
    public function find(string $contactId): ?array
    {
        if ($contactId === '' || str_contains($contactId, '/')) {
            throw new XeroBridgeException("[{$contactId}] is not a usable contact identifier.");
        }

        return $this->unwrapFirst(
            $this->client->get($this->endpoint().'/'.$this->pathSegment($contactId))
        );
    }

    /**
     * Exact-match lookup by email.
     *
     * Uses `where=EmailAddress=="..."`, which Xero documents as the optimised
     * form. It explicitly calls `EmailAddress.StartsWith(...)` an anti-pattern
     * and points at SearchTerm for substring matching instead.
     *
     * @return array<string, mixed>|null
     */
    public function findByEmail(string $email): ?array
    {
        return $this->findAllByEmail($email)[0] ?? null;
    }

    /**
     * Every contact with this email. Xero does not enforce uniqueness, so
     * duplicates are possible and silently taking the first can be wrong.
     *
     * @return list<array<string, mixed>>
     */
    public function findAllByEmail(string $email): array
    {
        $this->assertNoQuote($email, 'email address');

        return $this->unwrap($this->client->get($this->endpoint(), [
            'where' => sprintf('EmailAddress=="%s"', $email),
        ]));
    }

    /**
     * Exact-match lookup by contact code, Xero's ContactNumber.
     *
     * The code is the one identity an app can put on a contact and find it by
     * again: the name is the buyer's to change and may be shared by two
     * strangers, the email moves when they change jobs. Xero shows it nowhere
     * on screen but keeps it unique per organisation, so a match is THE
     * contact.
     *
     * @return array<string, mixed>|null
     */
    public function findByNumber(string $contactNumber): ?array
    {
        $contactNumber = trim($contactNumber);

        if ($contactNumber === '') {
            return null;
        }

        $this->assertNoQuote($contactNumber, 'contact number');

        return $this->unwrapFirst($this->client->get($this->endpoint(), [
            'where' => sprintf('ContactNumber=="%s"', $contactNumber),
        ]));
    }

    /** @return list<array<string, mixed>> */
    public function findAllByName(string $name): array
    {
        $this->assertNoQuote($name, 'name');

        return $this->unwrap($this->client->get($this->endpoint(), [
            'where' => sprintf('Name=="%s"', $name),
        ]));
    }

    /** Case-insensitive substring search across several fields. */
    public function search(string $term): array
    {
        return $this->unwrap($this->client->get($this->endpoint(), ['SearchTerm' => $term]));
    }

    /**
     * Create a contact.
     *
     * Uses PUT, which is CREATE-ONLY: Xero errors if the ContactName or
     * ContactNumber already exists. POST would instead silently upsert, and
     * an accidental upsert overwrites a real customer record.
     *
     * @param  array<string, mixed>  $contact
     * @return array<string, mixed>
     */
    public function create(array $contact): array
    {
        $this->assertValidName($contact['Name'] ?? null);

        $claim = $this->claimWrite('contact.create');

        try {
            $body = $this->client->put($this->endpoint(), ['Contacts' => [$contact]]);
        } catch (Throwable $e) {
            $this->releaseWriteOnProvenFailure($claim, $e);

            throw $e;
        }

        $created = $this->unwrapFirst($body) ?? [];

        $this->confirmWrite($claim, $created);

        return $created;
    }

    /**
     * Update an existing contact by ContactID. Omitted elements are preserved.
     *
     * @param  array<string, mixed>  $contact
     * @return array<string, mixed>
     */
    public function update(string $contactId, array $contact): array
    {
        return $this->unwrapFirst($this->client->post(
            $this->endpoint().'/'.$this->pathSegment($contactId),
            ['Contacts' => [$contact]],
        )) ?? [];
    }

    /**
     * Find a contact by one lookup key, or create it.
     *
     * Deliberately NOT built on POST /Contacts' implicit upsert. Xero warns:
     * "'Contact Name' may no longer be a unique field... we recommend all
     * developers use ContactID to uniquely reference contacts". With a POST
     * the loser of a race silently overwrites the winner's record; with an
     * explicit lookup then a create-only PUT, the loser gets a clean conflict
     * that is resolved by looking the winner up.
     *
     * Typed loosely on purpose: the key is validated at runtime, because a
     * caller can pass anything and the error message needs to name what they
     * actually sent.
     *
     * @param  array<string, string>  $lookup  exactly one of ContactNumber, EmailAddress or Name
     * @param  array<string, mixed>  $attributes  merged in when creating
     * @return array<string, mixed>
     */
    public function firstOrCreate(array $lookup, array $attributes = []): array
    {
        if (count($lookup) !== 1) {
            throw new InvalidArgumentException(
                'firstOrCreate() takes exactly one lookup key: ContactNumber, EmailAddress or Name.'
            );
        }

        $field = array_key_first($lookup);
        $value = (string) $lookup[$field];

        if (! in_array($field, ['ContactNumber', 'EmailAddress', 'Name'], true)) {
            throw new InvalidArgumentException(
                "Contacts can only be looked up by ContactNumber, EmailAddress or Name, got [{$field}]."
            );
        }

        if (($existing = $this->lookup($field, $value)) !== null) {
            return $existing;
        }

        try {
            return $this->create(array_merge($lookup, $attributes));
        } catch (XeroValidationException $e) {
            // Someone else created it between our lookup and our PUT. The
            // create-only PUT is what turns that into a clean error instead
            // of a silent overwrite.
            if (($winner = $this->lookup($field, $value)) !== null) {
                return $winner;
            }

            throw $e;
        }
    }

    /*
    |--------------------------------------------------------------------------
    | Buyer details
    |--------------------------------------------------------------------------
    |
    | The same contacts, made from a BuyerDetails so the TIN, registration or
    | ID number, SST number, phone and address land in the fields an
    | e-invoicing app reads -- the same fields in every application. Settings:
    | the `contacts` block of config/xero-bridge.php.
    */

    /**
     * Create a contact for this buyer, under their own name if Xero will take
     * it.
     *
     * Xero refuses a second contact with a name it already holds. That other
     * contact may be a different person with the same name, so it is never
     * used in this buyer's place. Instead, as XERO_CONTACT_NAME_CLASH says:
     * "Name (email)", then "Name (2)", "Name (3)"... up to
     * XERO_CONTACT_NAME_CLASH_MAX. Each try is one call to Xero, and a
     * refusal for anything other than the name is thrown at once.
     *
     * @return array<string, mixed>
     *
     * @throws XeroValidationException when Xero refuses for another reason, or
     *                                 every name tried is taken
     */
    public function createForBuyer(BuyerDetails $buyer, ?ContactSettings $settings = null): array
    {
        $settings ??= ContactSettings::fromConfig();
        $fields = $buyer->toContact($settings);
        $refused = null;

        foreach (self::namesFor($buyer, $settings) as $name) {
            try {
                return $this->create(['Name' => $name] + $fields);
            } catch (XeroValidationException $e) {
                if (! self::isNameClash($e)) {
                    throw $e;
                }

                $refused = $e;
            }
        }

        // Every candidate was taken. namesFor() always yields at least one
        // name, so a refusal is in hand.
        throw $refused ?? new XeroBridgeException('No contact name could be tried.');
    }

    /**
     * Put this buyer's details on a contact that already exists.
     *
     * The name is never changed: it may be a suffixed one, or one Finance
     * corrected by hand. Only what the buyer details hold is sent, so nothing
     * the caller did not mention is blanked.
     *
     * With $onlyBlanks, the contact is read first and only the fields it has
     * empty are written -- for a booking form whose details are not a better
     * source than Finance's own corrections. Nothing to write means no write.
     *
     * @return array<string, mixed> the contact as Xero returned it
     */
    public function updateForBuyer(
        string $contactId,
        BuyerDetails $buyer,
        bool $onlyBlanks = false,
        ?ContactSettings $settings = null,
    ): array {
        $fields = $buyer->toContact($settings ?? ContactSettings::fromConfig());

        if ($onlyBlanks) {
            $existing = $this->find($contactId) ?? throw new XeroBridgeException(
                "Xero has no contact [{$contactId}] to update."
            );

            $fields = self::blanksIn($existing, $fields);

            if ($fields === []) {
                return $existing;
            }
        }

        if ($fields === []) {
            return $this->find($contactId) ?? [];
        }

        return $this->update($contactId, $fields);
    }

    /**
     * The buyer's contact, found or made, and brought up to date as far as
     * the contact rules allow.
     *
     * Found in the order XERO_CONTACT_MATCH names (code, then email, by
     * default). A contact found by email or name that already carries a
     * DIFFERENT contact code is somebody else -- a colleague who shares an
     * inbox, a namesake -- and is passed over. Nothing found, a new contact
     * is made with the buyer's contact code, under createForBuyer()'s name
     * rules.
     *
     * On a contact Xero already has, by default:
     *   - empty fields are filled (XERO_CONTACT_FILL_BLANKS);
     *   - the TIN and BRN or ID number are replaced only when $verified says
     *     MyInvois has just confirmed the buyer's pair (XERO_CONTACT_REPLACE_VERIFIED);
     *   - anything else that differs is NOT written and comes back as a
     *     difference for the seller to look at (XERO_CONTACT_REPLACE_OTHERS).
     * The name is never changed.
     *
     * $contactId skips the search: the buyer's contact is already known, as
     * it is when a retried TIN check finishes a sale.
     */
    public function syncForBuyer(
        BuyerDetails $buyer,
        bool $verified = false,
        ?string $contactId = null,
        ?ContactSettings $settings = null,
    ): ContactSync {
        $settings ??= ContactSettings::fromConfig();
        $code = $settings->codeFor($buyer);

        [$existing, $foundBy] = $contactId !== null
            ? [$this->find($contactId), 'id']
            : $this->findForBuyer($buyer, $code, $settings);

        if ($existing === null) {
            try {
                $created = $this->createForBuyer(
                    $code === null ? $buyer : $buyer->with(['ContactNumber' => $code]),
                    $settings,
                );
                $this->joinGroup($created, $settings);

                return new ContactSync($created, true, null);
            } catch (XeroValidationException $e) {
                // Xero keeps a contact code unique, so a refusal can mean a
                // second sync for the same buyer made the contact between our
                // search and our create. That contact is theirs: bring it up
                // to date like any other found one.
                $existing = $code === null ? null : $this->findByNumber($code);

                if ($existing === null) {
                    throw $e;
                }

                $foundBy = 'code';
            }
        }

        $wanted = $buyer->toContact($settings);

        if ($code !== null) {
            $wanted['ContactNumber'] = $code;
        }

        $write = [];
        $differences = [];

        foreach ($wanted as $field => $value) {
            $have = self::comparable($field, $existing, $value);
            $want = self::comparable($field, ['_' => $value], $value, '_');

            if ($want === '' || strcasecmp($have, $want) === 0) {
                continue;
            }

            $allowed = match (true) {
                $have === '' => $settings->fillBlanks(),
                // A code on file is the contact's identity, never rewritten.
                $field === 'ContactNumber' => false,
                in_array($field, ['TaxNumber', 'CompanyNumber'], true) => $verified && $settings->replaceVerified(),
                default => $settings->replaceOthers(),
            };

            if ($allowed) {
                $write[$field] = $value;
            } elseif ($have !== '') {
                $differences[$field] = self::maskedPair($field, $have, $want);
            }
        }

        $contact = $write === [] ? $existing : ($this->update((string) $existing['ContactID'], $write) ?: $existing);
        $this->joinGroup($contact, $settings);

        return new ContactSync($contact, false, $foundBy, array_keys($write), $differences);
    }

    /**
     * The contact with this buyer's email, or a new one for them.
     *
     * Found by EMAIL ONLY, never by name: the contact holding a name may be a
     * different person with the same one, and invoicing them would send this
     * buyer's invoice to a stranger. A buyer with no email is always given a
     * new contact. A found contact is returned as it is; pass it to
     * updateForBuyer() to refresh its details.
     *
     * @return array<string, mixed>
     */
    public function findOrCreateForBuyer(BuyerDetails $buyer, ?ContactSettings $settings = null): array
    {
        $email = trim((string) $buyer->email);

        if ($email !== '' && ($found = $this->findByEmail($email)) !== null) {
            return $found;
        }

        return $this->createForBuyer($buyer, $settings);
    }

    /**
     * The names to try, in order: the buyer's own, then what the clash
     * setting allows. A suffix is fitted inside Xero's 255 characters by
     * shortening the name, never the suffix.
     *
     * @return list<string>
     */
    public static function namesFor(BuyerDetails $buyer, ContactSettings $settings): array
    {
        $names = [$buyer->name];
        $mode = $settings->nameClash();

        if ($mode === ContactSettings::CLASH_OFF) {
            return $names;
        }

        $email = trim((string) $buyer->email);

        if ($mode === ContactSettings::CLASH_EMAIL && $email !== '' && ! str_contains($email, '<') && ! str_contains($email, '>')) {
            $names[] = self::withSuffix($buyer->name, " ({$email})");
        }

        for ($n = 2; $n <= $settings->nameClashMax(); $n++) {
            $names[] = self::withSuffix($buyer->name, " ({$n})");
        }

        return array_values(array_unique($names));
    }

    /**
     * Whether Xero refused the NAME, as opposed to anything else about the
     * contact. Its wording: "The contact name X is already assigned to another
     * contact. The contact name must be unique across all active contacts."
     */
    public static function isNameClash(XeroValidationException $e): bool
    {
        foreach ([...$e->validationErrors(), $e->getMessage()] as $message) {
            $message = strtolower((string) $message);

            if (str_contains($message, 'contact name')
                && (str_contains($message, 'already assigned') || str_contains($message, 'must be unique'))) {
                return true;
            }
        }

        return false;
    }

    private static function withSuffix(string $name, string $suffix): string
    {
        $room = 255 - mb_strlen($suffix);

        // rtrim: a cut can end on a space, and Xero refuses a doubled one.
        return rtrim(mb_substr($name, 0, $room)).$suffix;
    }

    /**
     * The fields the contact has empty. Phones and Addresses are compared on
     * the entry of the same type, so a DEFAULT phone is not taken as filled
     * because a MOBILE one is.
     *
     * @param  array<string, mixed>  $existing  the contact as Xero returned it
     * @param  array<string, mixed>  $fields
     * @return array<string, mixed>
     */
    private static function blanksIn(array $existing, array $fields): array
    {
        $gaps = [];

        foreach ($fields as $field => $value) {
            $have = match ($field) {
                'Phones' => self::firstOfType($existing['Phones'] ?? [], 'PhoneType', (string) ($value[0]['PhoneType'] ?? ''), 'PhoneNumber'),
                'Addresses' => self::firstOfType($existing['Addresses'] ?? [], 'AddressType', (string) ($value[0]['AddressType'] ?? ''), 'AddressLine1'),
                default => is_scalar($existing[$field] ?? null) ? trim((string) $existing[$field]) : '',
            };

            if ($have === '') {
                $gaps[$field] = $value;
            }
        }

        return $gaps;
    }

    /**
     * The first contact the match order finds that can be this buyer.
     *
     * A contact found by email or name that carries a contact code other than
     * the buyer's is someone else: a colleague on a shared inbox, a namesake.
     * It is passed over, and the search goes on. With no code for the buyer
     * (no ID given, or XERO_CONTACT_CODE=none) there is nothing to tell them
     * apart by, and the first is taken, as findOrCreateForBuyer() does.
     *
     * An email or name with a double quote cannot be put in a Xero filter, so
     * that way of matching is skipped rather than the sale failing.
     *
     * @phpstan-impure
     *
     * @return array{0: array<string, mixed>|null, 1: string|null}
     */
    private function findForBuyer(BuyerDetails $buyer, ?string $code, ContactSettings $settings): array
    {
        $email = trim((string) $buyer->email);

        foreach ($settings->match() as $by) {
            $candidates = match ($by) {
                'code' => $code === null ? [] : array_filter([$this->findByNumber($code)]),
                'email' => $email === '' || str_contains($email, '"') ? [] : $this->findAllByEmail($email),
                default => str_contains($buyer->name, '"') ? [] : $this->findAllByName($buyer->name),
            };

            foreach ($candidates as $contact) {
                $theirs = trim((string) ($contact['ContactNumber'] ?? ''));

                if ($by === 'code' || $code === null || $theirs === '' || strcasecmp($theirs, $code) === 0) {
                    return [$contact, $by];
                }
            }
        }

        return [null, null];
    }

    /**
     * A field's value as text that two sources can be compared on: trimmed,
     * single-spaced, and for a phone its digits only, so "012-345 6789" and
     * "0123456789" are the same number. Phones and Addresses are read from
     * the entry of the type being written, as blanksIn() does. Empty means
     * the source has nothing for it.
     *
     * @param  array<string, mixed>  $source  a contact, or ['_' => the value]
     */
    private static function comparable(string $field, array $source, mixed $value, ?string $key = null): string
    {
        $held = $source[$key ?? $field] ?? null;

        if ($field === 'Phones' || $field === 'Addresses') {
            $type = (string) ($value[0][$field === 'Phones' ? 'PhoneType' : 'AddressType'] ?? '');
            $entry = [];

            foreach (is_array($held) ? $held : [] as $row) {
                if (is_array($row) && strcasecmp((string) ($row[$field === 'Phones' ? 'PhoneType' : 'AddressType'] ?? ''), $type) === 0) {
                    $entry = $row;

                    break;
                }
            }

            if ($field === 'Phones') {
                $number = ($entry['PhoneCountryCode'] ?? '').($entry['PhoneAreaCode'] ?? '').($entry['PhoneNumber'] ?? '');

                return (string) preg_replace('/\D+/', '', (string) $number);
            }

            $parts = [];

            foreach (['AddressLine1', 'AddressLine2', 'AddressLine3', 'AddressLine4', 'City', 'Region', 'PostalCode', 'Country'] as $part) {
                $parts[] = trim((string) ($entry[$part] ?? ''));
            }

            return self::singleSpaced(implode(', ', array_filter($parts, static fn (string $p): bool => $p !== '')));
        }

        if (is_scalar($held)) {
            return self::singleSpaced((string) $held);
        }

        return $held === null || $held === [] ? '' : (string) json_encode($held);
    }

    /**
     * [on file, given] for a difference. A personal ID number -- NRIC,
     * passport or army number in CompanyNumber -- and an individual's TIN are
     * masked on both sides, because a difference is meant to be shown to
     * someone.
     *
     * @return array{0: string, 1: string}
     */
    private static function maskedPair(string $field, string $have, string $want): array
    {
        $mask = static function (string $value) use ($field): string {
            $personal = match ($field) {
                'CompanyNumber' => preg_match('/^(NRIC|PASSPORT|ARMY)/i', $value) === 1,
                // An individual's TIN starts IG; a company's does not.
                'TaxNumber' => stripos($value, 'IG') === 0,
                default => false,
            };

            return $personal ? IdType::mask($value) : $value;
        };

        return [$mask($have), $mask($want)];
    }

    /**
     * Put the contact in the XERO_CONTACT_GROUP group, made if Xero has none.
     *
     * Skipped when the contact already shows it as one of its groups. Never
     * fatal: the contact is right whether or not it is grouped, so a failure
     * here -- a missing scope, say -- is reported and the sync goes on.
     *
     * @param  array<string, mixed>  $contact
     */
    private function joinGroup(array $contact, ContactSettings $settings): void
    {
        $group = $settings->group();
        $contactId = trim((string) ($contact['ContactID'] ?? ''));

        if ($group === null || $contactId === '') {
            return;
        }

        foreach (is_array($contact['ContactGroups'] ?? null) ? $contact['ContactGroups'] : [] as $member) {
            if (is_array($member) && strcasecmp(trim((string) ($member['Name'] ?? '')), $group) === 0) {
                return;
            }
        }

        try {
            $groups = new ContactGroups($this->client, $this->defaults, $this->connectionKey);
            $groupId = (string) ($groups->findOrCreate($group)['ContactGroupID'] ?? '');

            if ($groupId !== '') {
                $groups->addContacts($groupId, [$contactId]);
            }
        } catch (Throwable $e) {
            report($e);
        }
    }

    private static function singleSpaced(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', $value));
    }

    private static function firstOfType(mixed $rows, string $key, string $type, string $field): string
    {
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && strcasecmp((string) ($row[$key] ?? ''), $type) === 0) {
                return trim((string) ($row[$field] ?? ''));
            }
        }

        return '';
    }

    /**
     * Marked impure because it performs a live lookup against Xero: calling
     * it twice with the same arguments can legitimately give different
     * answers, which is exactly the race firstOrCreate() resolves.
     *
     * @phpstan-impure
     *
     * @return array<string, mixed>|null
     */
    private function lookup(string $field, string $value): ?array
    {
        return match ($field) {
            'ContactNumber' => $this->findByNumber($value),
            'EmailAddress' => $this->findByEmail($value),
            default => $this->findAllByName($value)[0] ?? null,
        };
    }

    private function assertValidName(mixed $name): void
    {
        if (! is_string($name) || trim($name) === '') {
            throw new InvalidArgumentException('A contact needs a Name.');
        }

        // Xero's documented rules, checked here so the failure names the rule
        // rather than arriving as a generic validation error.
        if (mb_strlen($name) > 255) {
            throw new InvalidArgumentException('A contact Name cannot exceed 255 characters.');
        }

        if (str_contains($name, '<') || str_contains($name, '>')) {
            throw new InvalidArgumentException('A contact Name cannot contain angle brackets.');
        }

        if ($name !== trim($name)) {
            throw new InvalidArgumentException('A contact Name cannot start or end with whitespace.');
        }

        if (preg_match('/\s{2,}/', $name) === 1) {
            throw new InvalidArgumentException('A contact Name cannot contain repeated spaces.');
        }
    }

    private function assertNoQuote(string $value, string $label): void
    {
        if (str_contains($value, '"')) {
            throw new InvalidArgumentException(
                "A {$label} used in a Xero filter cannot contain a double quote."
            );
        }
    }
}
