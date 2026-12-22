<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Resources;

use DateTimeInterface;
use InvalidArgumentException;
use Peoplelogy\XeroBridge\Resources\Concerns\HasHistory;
use Peoplelogy\XeroBridge\Support\Clock;
use Peoplelogy\XeroBridge\Support\IdempotencyKey;
use Peoplelogy\XeroBridge\Support\XeroDate;
use Throwable;

/**
 * Credit notes: money owed back to a customer, or taken off what they owe.
 *
 * A credit note is money, so create() is protected the way an invoice is:
 * an Idempotency-Key on the request, and the write ledger when the app names
 * its record with for(). Send the same create twice and Xero, or the ledger
 * after Xero's six minutes, turns the second away.
 *
 * Draft by default is the app's choice to make, not the package's: pass
 * Status. An e-invoicing app that sends every APPROVED credit note on to the
 * tax authority makes approval the moment it leaves, so most apps draft it
 * and let Finance approve.
 */
class CreditNotes extends Resource
{
    use HasHistory;

    /** A sales credit note, against an invoice the organisation raised. */
    public const SALES = 'ACCRECCREDIT';

    /** A purchase credit note, from a supplier. */
    public const PURCHASES = 'ACCPAYCREDIT';

    protected function endpoint(): string
    {
        return 'CreditNotes';
    }

    /**
     * Create one credit note. Type defaults to a sales credit note.
     *
     * @param  array<string, mixed>  $creditNote
     * @return array<string, mixed>
     */
    public function create(array $creditNote, ?string $idempotencyKey = null): array
    {
        $creditNote['Type'] ??= self::SALES;

        if (! in_array($creditNote['Type'], [self::SALES, self::PURCHASES], true)) {
            throw new InvalidArgumentException(sprintf(
                'A credit note Type is %s or %s, got [%s].',
                self::SALES,
                self::PURCHASES,
                is_scalar($creditNote['Type']) ? (string) $creditNote['Type'] : get_debug_type($creditNote['Type']),
            ));
        }

        if (! is_array($creditNote['Contact'] ?? null) || $creditNote['Contact'] === []) {
            throw new InvalidArgumentException('A credit note needs a Contact, e.g. [\'ContactID\' => ...].');
        }

        $key = $idempotencyKey ?? IdempotencyKey::generate();
        IdempotencyKey::assertValid($key);

        // Claimed BEFORE the request leaves, as for an invoice.
        $claim = $this->claimWrite('credit_note.create', $key);

        try {
            $body = $this->client->post(
                $this->endpoint(),
                ['CreditNotes' => [$creditNote]],
                ['Idempotency-Key' => $key],
            );
        } catch (Throwable $e) {
            $this->releaseWriteOnProvenFailure($claim, $e);

            throw $e;
        }

        $created = $this->unwrapFirst($body) ?? [];

        $this->confirmWrite($claim, $created);

        return $created;
    }

    /**
     * By CreditNoteID or CreditNoteNumber. One Xero does not know is a 404,
     * thrown as XeroRequestException, as for every find() by id.
     *
     * @return array<string, mixed>|null
     */
    public function find(string $idOrNumber): ?array
    {
        return $this->unwrapFirst($this->client->get($this->uri($idOrNumber)));
    }

    /**
     * One page of credit notes. Takes Xero's own query parameters: where,
     * order, page.
     *
     * @param  array<string, mixed>  $query
     * @return list<array<string, mixed>>
     */
    public function list(array $query = []): array
    {
        return $this->unwrap($this->client->get($this->endpoint(), $query));
    }

    /**
     * Every credit note raised against one contact, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function forContact(string $contactId): array
    {
        if ($contactId === '' || str_contains($contactId, '"')) {
            throw new InvalidArgumentException("[{$contactId}] is not a usable contact identifier.");
        }

        return $this->list([
            'where' => sprintf('Contact.ContactID==guid("%s")', $contactId),
            'order' => 'Date DESC',
        ]);
    }

    /**
     * Set the credit note against an invoice. The credit note must be
     * approved (AUTHORISED) first, and the amount cannot exceed what is left
     * on either of them; Xero refuses otherwise and says which.
     *
     * The date defaults to today on the package's clock.
     *
     * @return array<string, mixed> the allocation as Xero stored it
     */
    public function allocate(
        string $creditNoteId,
        string $invoiceId,
        int|float|string $amount,
        DateTimeInterface|string|null $date = null,
    ): array {
        if (! is_numeric($amount) || (float) $amount <= 0) {
            throw new InvalidArgumentException('An allocation amount must be a number above zero.');
        }

        if ($invoiceId === '') {
            throw new InvalidArgumentException('An allocation needs the invoice it is set against.');
        }

        $body = $this->client->put($this->uri($creditNoteId).'/Allocations', [
            'Allocations' => [[
                'Invoice' => ['InvoiceID' => $invoiceId],
                'Amount' => (float) $amount,
                'Date' => XeroDate::toApiDate($date ?? Clock::now()),
            ]],
        ]);

        $allocations = $body['Allocations'] ?? [];

        return is_array($allocations) && is_array($allocations[0] ?? null) ? $allocations[0] : [];
    }

    /** @return array<string, mixed> */
    public function authorise(string $idOrNumber): array
    {
        return $this->setStatus($idOrNumber, 'AUTHORISED');
    }

    /**
     * Void an approved credit note. Xero refuses once any of it is allocated
     * or paid out; remove those first.
     *
     * @return array<string, mixed>
     */
    public function void(string $idOrNumber): array
    {
        return $this->setStatus($idOrNumber, 'VOIDED');
    }

    /**
     * Delete a credit note that was never approved (DRAFT or SUBMITTED).
     *
     * @return array<string, mixed>
     */
    public function delete(string $idOrNumber): array
    {
        return $this->setStatus($idOrNumber, 'DELETED');
    }

    /** @return array<string, mixed> */
    private function setStatus(string $idOrNumber, string $status): array
    {
        return $this->unwrapFirst($this->client->post(
            $this->uri($idOrNumber),
            ['CreditNotes' => [['Status' => $status]]],
        )) ?? [];
    }

    private function uri(string $idOrNumber): string
    {
        if ($idOrNumber === '' || str_contains($idOrNumber, '/')) {
            throw new InvalidArgumentException("[{$idOrNumber}] is not a usable credit note identifier.");
        }

        return $this->endpoint().'/'.$this->pathSegment($idOrNumber);
    }
}
