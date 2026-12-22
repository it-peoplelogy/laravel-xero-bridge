<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Contacts;

/**
 * What syncForBuyer() did with a buyer's contact.
 *
 * `differences` is what the buyer gave that the contact holds otherwise and
 * the rules did not let the package write: for the seller to look at. Each is
 * [field => [on file, given]], with an ID number masked on both sides.
 */
final class ContactSync
{
    /**
     * @param  array<string, mixed>  $contact  the contact as Xero last returned it
     * @param  list<string>  $written  the fields written to an existing contact
     * @param  array<string, array{0: string, 1: string}>  $differences
     */
    public function __construct(
        public readonly array $contact,
        public readonly bool $created,
        public readonly ?string $foundBy,
        public readonly array $written = [],
        public readonly array $differences = [],
    ) {}

    public function contactId(): string
    {
        return (string) ($this->contact['ContactID'] ?? '');
    }

    public function hasDifferences(): bool
    {
        return $this->differences !== [];
    }
}
