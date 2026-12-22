<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Resources;

use InvalidArgumentException;
use Peoplelogy\XeroBridge\Exceptions\XeroValidationException;

/**
 * Contact groups: the filter Finance uses to tell one app's buyers from the
 * rest of the organisation's contacts.
 *
 * Xero keeps a deleted group, with Status DELETED, and still answers a lookup
 * by its id. Every lookup by name here asks for ACTIVE groups only, so a
 * group deleted in Xero is never quietly filled again: the next
 * findOrCreate() makes a new one.
 */
class ContactGroups extends Resource
{
    protected function endpoint(): string
    {
        return 'ContactGroups';
    }

    /**
     * Every active group, without its members (Xero lists those only when
     * one group is read by id).
     *
     * @return list<array<string, mixed>>
     */
    public function all(): array
    {
        return $this->unwrap($this->client->get($this->endpoint(), [
            'where' => 'Status=="ACTIVE"',
        ]));
    }

    /**
     * One group by id, with its Contacts. An id Xero does not know is a 404,
     * thrown as XeroRequestException, as for every find() by id.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $groupId): ?array
    {
        return $this->unwrapFirst($this->client->get($this->groupUri($groupId)));
    }

    /**
     * The active group with exactly this name, or null.
     *
     * Impure: a live lookup, which findOrCreate() asks twice
     * across a race and must not have answered from memory.
     *
     * @phpstan-impure
     *
     * @return array<string, mixed>|null
     */
    public function findByName(string $name): ?array
    {
        $name = $this->validName($name);

        return $this->unwrapFirst($this->client->get($this->endpoint(), [
            'where' => sprintf('Name=="%s" AND Status=="ACTIVE"', $name),
        ]));
    }

    /**
     * Make a group. Xero refuses a second active group with the same name.
     *
     * @return array<string, mixed>
     */
    public function create(string $name): array
    {
        $body = $this->client->put($this->endpoint(), [
            'ContactGroups' => [['Name' => $this->validName($name)]],
        ]);

        return $this->unwrapFirst($body) ?? [];
    }

    /**
     * The active group with this name, made if there is none.
     *
     * Two processes can both find nothing and both create. Xero refuses the
     * second, and the loser then finds the winner's group rather than failing.
     *
     * @return array<string, mixed>
     */
    public function findOrCreate(string $name): array
    {
        if (($found = $this->findByName($name)) !== null) {
            return $found;
        }

        try {
            return $this->create($name);
        } catch (XeroValidationException $e) {
            if (($winner = $this->findByName($name)) !== null) {
                return $winner;
            }

            throw $e;
        }
    }

    /**
     * Put contacts in a group. Adding a contact that is already a member is
     * not an error in Xero, so this is safe to repeat.
     *
     * @param  list<string>  $contactIds
     */
    public function addContacts(string $groupId, array $contactIds): void
    {
        $contacts = [];

        foreach ($contactIds as $contactId) {
            $contactId = trim((string) $contactId);

            if ($contactId !== '') {
                $contacts[] = ['ContactID' => $contactId];
            }
        }

        if ($contacts === []) {
            return;
        }

        $this->client->put($this->groupUri($groupId).'/Contacts', ['Contacts' => $contacts]);
    }

    /** Take one contact out of a group. The contact itself is untouched. */
    public function removeContact(string $groupId, string $contactId): void
    {
        if ($contactId === '' || str_contains($contactId, '/')) {
            throw new InvalidArgumentException("[{$contactId}] is not a usable contact identifier.");
        }

        $this->client->request('DELETE', $this->groupUri($groupId).'/Contacts/'.$this->pathSegment($contactId));
    }

    private function groupUri(string $groupId): string
    {
        if ($groupId === '' || str_contains($groupId, '/')) {
            throw new InvalidArgumentException("[{$groupId}] is not a usable contact group identifier.");
        }

        return $this->endpoint().'/'.$this->pathSegment($groupId);
    }

    private function validName(string $name): string
    {
        $name = trim($name);

        if ($name === '') {
            throw new InvalidArgumentException('A contact group needs a name.');
        }

        // The name goes into a Xero filter, where a quote would end the string.
        if (str_contains($name, '"')) {
            throw new InvalidArgumentException('A contact group name used in a Xero filter cannot contain a double quote.');
        }

        return $name;
    }
}
