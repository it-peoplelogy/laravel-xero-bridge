<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Resources\Concerns;

use InvalidArgumentException;

/**
 * "History and notes" on a Xero record: read it, add to it.
 *
 * For what Xero has no field for -- who asked for a change, which booking an
 * invoice came from, what a check found. The Notes box on Xero's contact
 * screen is NOT this, and is not in the API at all; History is what the API
 * can write, and it shows at the foot of the same page.
 *
 * A note is permanent. Nobody, in Xero or through the API, can edit or delete
 * a History record, so whatever goes in stays for the life of the
 * organisation. Never put an IC, passport or other ID number in one, not even
 * masked: an app that needs to say "the ID changed" says that, without the
 * number.
 */
trait HasHistory
{
    /** Xero's limit on one History record, in characters. */
    public const NOTE_LIMIT = 2500;

    /**
     * Every History record, in the order Xero returns them: each has Details,
     * Changes (e.g. "Note", "Created", "Updated"), User and DateUTC.
     *
     * @return list<array<string, mixed>>
     */
    public function history(string $id): array
    {
        $body = $this->client->get($this->historyUri($id));
        $records = $body['HistoryRecords'] ?? [];

        return is_array($records) ? array_values(array_filter($records, 'is_array')) : [];
    }

    /**
     * Add a note. Longer than Xero's 2,500 characters, it is cut to fit and
     * ends with "…", rather than refused: a refusal would lose the whole note
     * over its last few words.
     *
     * @return array<string, mixed> the record as Xero stored it
     */
    public function addNote(string $id, string $note): array
    {
        $note = trim($note);

        if ($note === '') {
            throw new InvalidArgumentException('A History note cannot be empty.');
        }

        if (mb_strlen($note) > self::NOTE_LIMIT) {
            $note = mb_substr($note, 0, self::NOTE_LIMIT - 1).'…';
        }

        $body = $this->client->put($this->historyUri($id), [
            'HistoryRecords' => [['Details' => $note]],
        ]);

        $records = $body['HistoryRecords'] ?? [];

        return is_array($records) && is_array($records[0] ?? null) ? $records[0] : [];
    }

    private function historyUri(string $id): string
    {
        if ($id === '' || str_contains($id, '/')) {
            throw new InvalidArgumentException("[{$id}] is not a usable Xero identifier.");
        }

        return $this->endpoint().'/'.$this->pathSegment($id).'/History';
    }
}
