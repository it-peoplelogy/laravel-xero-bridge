<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\EInvoice;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Mail;
use InvalidArgumentException;
use Peoplelogy\XeroBridge\Contacts\BuyerDetails;
use Peoplelogy\XeroBridge\Contacts\ContactSettings;
use Peoplelogy\XeroBridge\Contacts\ContactSync;
use Peoplelogy\XeroBridge\EInvoice\Models\EInvoiceChoice;
use Peoplelogy\XeroBridge\Events\EInvoiceTinGaveUp;
use Peoplelogy\XeroBridge\Events\EInvoiceTinRefused;
use Peoplelogy\XeroBridge\Events\EInvoiceTinVerified;
use Peoplelogy\XeroBridge\MyInvois\MyInvoisClient;
use Peoplelogy\XeroBridge\MyInvois\TinCheck;
use Peoplelogy\XeroBridge\Support\Clock;
use Peoplelogy\XeroBridge\XeroBridgeManager;
use Throwable;

/**
 * A sale's e-invoice, from the buyer's answer before payment to a TIN LHDN
 * finally checks.
 *
 *     // On the booking form, before payment:
 *     $choice = EInvoice::choose($order, $buyer);      // or EInvoice::decline($order)
 *     if (! $choice->canPay()) { ...show the TIN error beside its field... }
 *
 *     // Once the sale is made, paid or invoiced:
 *     EInvoice::saleMade($order, $paidAt, $invoiceId, $contactId, held: $choice->shouldHoldInvoice());
 *
 *     // Every few minutes, on the scheduler:
 *     php artisan myinvois:retry-tin-checks
 *
 * A buyer who answers twice (corrects a TIN, changes their mind) changes the
 * same row: there is one choice per sale.
 */
class EInvoice
{
    public function __construct(
        private readonly MyInvoisClient $myinvois,
        private readonly XeroBridgeManager $xero,
    ) {}

    /**
     * The buyer wants an e-invoice in their own name: record their details
     * and ask LHDN about their TIN.
     *
     * The answer is on the choice: canPay() says whether they may go on,
     * tin_status and tin_reason say what LHDN said. LHDN out of reach is
     * `unavailable`, and the retry takes it from there.
     */
    public function choose(
        Model $sale,
        BuyerDetails $buyer,
        string $kind = EInvoiceChoice::INDIVIDUAL,
        ?string $connection = null,
    ): EInvoiceChoice {
        if (! in_array($kind, [EInvoiceChoice::INDIVIDUAL, EInvoiceChoice::COMPANY], true)) {
            throw new InvalidArgumentException("A buyer is an individual or a company, got [{$kind}].");
        }

        if (trim((string) $buyer->tin) === '' || $buyer->idType === null || trim((string) $buyer->idValue) === '') {
            throw new InvalidArgumentException('An e-invoice needs the buyer\'s TIN, ID type and ID number.');
        }

        $check = $this->myinvois->for($sale)->check((string) $buyer->tin, $buyer->idType, (string) $buyer->idValue);
        $choice = $this->row($sale);

        // Different details before the sale is made can be a different buyer
        // (the colleague who pays for the team, say), so the contact found
        // for the first ones is not assumed: syncContact() searches again.
        if ($choice->sale_at === null && $choice->details !== $buyer->toArray()) {
            $choice->xero_contact_id = null;
        }

        $choice->fill([
            'connection' => $connection ?? $choice->connection,
            'wants_einvoice' => true,
            'decided_at' => self::storedNow(),
            'buyer_kind' => $kind,
            'details' => $buyer->toArray(),
            'id_type' => $buyer->idType->value,
            'tin_last4' => mb_substr(trim((string) $buyer->tin), -4),
        ]);

        $this->recordCheck($choice, $check, firstTry: true);
        $choice->save();

        return $choice;
    }

    /**
     * The buyer wants no e-invoice. Recorded, so the seller can show they
     * were asked; nothing is written to the buyer's contact for it.
     */
    public function decline(Model $sale, string $kind = EInvoiceChoice::INDIVIDUAL, ?string $connection = null): EInvoiceChoice
    {
        $choice = $this->row($sale);

        $choice->fill([
            'connection' => $connection ?? $choice->connection,
            'wants_einvoice' => false,
            'decided_at' => self::storedNow(),
            'buyer_kind' => $kind,
            'details' => null,
            'id_type' => null,
            'tin_last4' => null,
            'tin_status' => null,
            'tin_reason' => null,
            'tin_checked_at' => null,
            'next_attempt_at' => null,
            'retry_stopped_at' => null,
            'retry_outcome' => null,
        ]);

        $choice->save();

        return $choice;
    }

    public function for(Model $sale): ?EInvoiceChoice
    {
        return EInvoiceChoice::query()
            ->where('sale_type', $sale->getMorphClass())
            ->where('sale_id', (string) $sale->getKey())
            ->first();
    }

    /**
     * The sale was made: paid, or invoiced first. Starts the buyer's window
     * and tells the retry which invoice and contact to finish.
     *
     * Called again later (the invoice of a booking paid after it was
     * invoiced, say), it keeps the first moment and takes the newer ids.
     */
    public function saleMade(
        Model $sale,
        DateTimeInterface $at,
        ?string $xeroInvoiceId = null,
        ?string $xeroContactId = null,
        bool $held = false,
    ): ?EInvoiceChoice {
        $choice = $this->for($sale);

        if ($choice === null) {
            return null;
        }

        $choice->sale_at ??= self::stored($at);
        $choice->xero_invoice_id = $xeroInvoiceId ?? $choice->xero_invoice_id;
        $choice->xero_contact_id = $xeroContactId ?? $choice->xero_contact_id;
        $choice->invoice_held = $held || $choice->invoice_held;

        if ($choice->awaitingRetry()) {
            $choice->retry_until = self::stored($choice->window()?->closesAt);
        }

        $choice->save();

        return $choice;
    }

    /**
     * Put the buyer's details on their Xero contact, under the contact rules
     * (config/xero-bridge.php, `contacts`), and remember which contact it is.
     *
     * Call it once the buyer may pay, before the invoice is raised, and raise
     * the invoice to $sync->contactId(). The TIN and ID number count as
     * verified only when LHDN said VALID -- not for a general TIN, which must
     * never replace a buyer's own on a contact that has one.
     *
     * Differences the rules did not let it write are emailed to Finance
     * (EINVOICE_FINANCE_EMAIL) and are on the result for the app's
     * own screens.
     */
    public function syncContact(EInvoiceChoice $choice, ?ContactSettings $settings = null): ContactSync
    {
        $buyer = $choice->buyer() ?? throw new InvalidArgumentException(
            'This sale has no buyer details to put on a contact: the buyer wanted no e-invoice.'
        );

        $sync = $this->xero->connection($choice->connection)->contacts()->syncForBuyer(
            $buyer,
            verified: $choice->tin_status === TinCheck::VALID,
            contactId: $choice->xero_contact_id,
            settings: $settings,
        );

        if ($sync->contactId() !== '') {
            $choice->xero_contact_id = $sync->contactId();
            $choice->save();
        }

        if ($sync->hasDifferences()) {
            $this->tellFinance($choice, 'The buyer\'s Xero contact holds details other than the ones given for their e-invoice.', $sync);
        }

        return $sync;
    }

    /**
     * Whether the buyer may ask for an e-invoice themselves now, after
     * paying: only with EINVOICE_REQUEST_AFTER_PAYMENT on, and only while
     * the window is open.
     */
    public function acceptsLateRequest(Model $sale, ?DateTimeInterface $now = null): bool
    {
        $settings = EInvoiceSettings::fromConfig();

        if (! $settings->requestAfterPayment()) {
            return false;
        }

        $window = $this->for($sale)?->window($settings);

        return $window !== null && $window->isOpen($now);
    }

    /**
     * The line telling a buyer where to write about payments and late
     * e-invoice requests, in the app's language; null when no address is
     * set.
     */
    public function enquiryLine(?string $locale = null): ?string
    {
        $email = EInvoiceSettings::fromConfig()->enquiryEmail();

        return $email === null ? null : (string) trans('xero-bridge::einvoice.enquiry', ['email' => $email], $locale);
    }

    /**
     * LHDN's classification code for a line with this item code, from the
     * map in the `classification` settings; the default (022, Others) for
     * an item not in it or a line with no item. For the monthly consolidated
     * e-invoice, Classification::fromConfig()->consolidated().
     */
    public function classificationFor(?string $itemCode): string
    {
        return Classification::fromConfig()->forItem($itemCode);
    }

    /**
     * One retry of one choice. Returns what happened, in a word:
     * verified, refused, gave_up, waiting or skipped.
     */
    public function retry(EInvoiceChoice $choice, bool $dryRun = false): string
    {
        if (! $choice->awaitingRetry()) {
            return 'skipped';
        }

        $now = self::storedNow();

        if ($choice->retry_until !== null && $now->greaterThan($choice->retry_until)) {
            if (! $dryRun) {
                $this->stop($choice, EInvoiceChoice::GAVE_UP);
                $this->tellFinance($choice, 'An e-invoice TIN check gave up: the window closed with LHDN still not answering.');
                EInvoiceTinGaveUp::dispatch($choice);
            }

            return EInvoiceChoice::GAVE_UP;
        }

        $buyer = $choice->buyer();

        if ($dryRun || $buyer === null || $buyer->idType === null) {
            return $dryRun ? 'waiting' : 'skipped';
        }

        $check = $this->myinvois->check((string) $buyer->tin, $buyer->idType, (string) $buyer->idValue);
        $this->recordCheck($choice, $check, firstTry: false);

        if ($check->accepted()) {
            $this->stop($choice, EInvoiceChoice::VERIFIED);
            $this->finishVerified($choice);
            EInvoiceTinVerified::dispatch($choice);

            return EInvoiceChoice::VERIFIED;
        }

        if ($check->status === TinCheck::INVALID) {
            $this->stop($choice, EInvoiceChoice::REFUSED);
            $this->tellFinance($choice, 'An e-invoice TIN check was refused by LHDN on a retry ('.($check->reason ?? 'no reason given').').');
            EInvoiceTinRefused::dispatch($choice);

            return EInvoiceChoice::REFUSED;
        }

        $choice->save();

        return 'waiting';
    }

    /**
     * A moment as the database must receive it: in the app's own timezone.
     *
     * Eloquent writes a date's wall-clock time and drops its offset, and reads
     * it back as the app's timezone. A deadline worked out in Malaysian time
     * and saved as it is comes back eight hours late on a UTC app, so the
     * retry would run past the end of the window it was meant to stop at.
     */
    private static function stored(?DateTimeInterface $at): ?CarbonImmutable
    {
        return $at === null ? null : EInvoiceChoice::moment($at);
    }

    /** Now, as the database must receive it: see stored(). */
    private static function storedNow(): CarbonImmutable
    {
        return EInvoiceChoice::moment(Clock::now());
    }

    /** One row per sale: the existing one, or a new one not yet saved. */
    private function row(Model $sale): EInvoiceChoice
    {
        return $this->for($sale) ?? new EInvoiceChoice([
            'sale_type' => $sale->getMorphClass(),
            'sale_id' => (string) $sale->getKey(),
        ]);
    }

    private function recordCheck(EInvoiceChoice $choice, TinCheck $check, bool $firstTry): void
    {
        $settings = EInvoiceSettings::fromConfig();
        $now = self::storedNow();

        $choice->tin_status = $check->status;
        $choice->tin_reason = $check->reason;
        $choice->tin_checked_at = $now;

        if ($firstTry) {
            $choice->attempts = 1;
            $choice->retry_stopped_at = null;
            $choice->retry_outcome = null;
            // Until the sale is made, the window runs from now: a buyer who
            // never pays is not retried for ever.
            $choice->retry_until = self::stored(($choice->window($settings) ?? EInvoiceWindow::from($now, $settings))->closesAt);
        } else {
            $choice->attempts++;
        }

        $choice->next_attempt_at = $check->status === TinCheck::UNAVAILABLE
            ? $now->addMinutes($settings->retryEveryMinutes())
            : null;
    }

    private function stop(EInvoiceChoice $choice, string $outcome): void
    {
        $choice->retry_stopped_at = self::storedNow();
        $choice->retry_outcome = $outcome;
        $choice->next_attempt_at = null;
        $choice->save();
    }

    /**
     * The TIN passed: put the checked TIN and ID number on the buyer's
     * contact, then approve the held invoice, if the app left that to the
     * package. The contact goes first because the e-invoicing app reads the
     * buyer from it when the approved invoice reaches it.
     *
     * A failure here is logged, not thrown: the verdict is already recorded,
     * and the listener can still finish the job. A contact that could not be
     * brought up to date keeps its invoice held, and Finance is told.
     */
    private function finishVerified(EInvoiceChoice $choice): void
    {
        if ($choice->xero_contact_id !== null) {
            try {
                $this->syncContact($choice);
            } catch (Throwable $e) {
                report($e);
                $this->tellFinance($choice, 'An e-invoice TIN check passed, but the buyer\'s Xero contact could not be updated, so the invoice was left held.');

                return;
            }
        }

        if (! $choice->invoice_held || $choice->xero_invoice_id === null
            || ! EInvoiceSettings::fromConfig()->approveWhenVerified()) {
            return;
        }

        try {
            $this->xero->connection($choice->connection)->invoices()->authorise($choice->xero_invoice_id);
            $choice->invoice_held = false;
            $choice->save();
        } catch (Throwable $e) {
            report($e);
        }
    }

    /**
     * A short plain email: which sale, what happened, the id type and the last
     * four of the TIN. Never the ID number or the whole TIN. For a contact
     * that holds other details, which fields differ: the TIN and ID number
     * masked as ContactSync gives them, the rest named only, to be compared
     * in Xero.
     */
    private function tellFinance(EInvoiceChoice $choice, string $what, ?ContactSync $sync = null): void
    {
        $to = EInvoiceSettings::fromConfig()->financeEmails();

        if ($to === []) {
            return;
        }

        $lines = [
            $what,
            '',
            'Sale: '.class_basename($choice->sale_type).' #'.$choice->sale_id,
            $choice->xero_invoice_id === null ? null : 'Xero invoice: '.$choice->xero_invoice_id
                .($choice->invoice_held ? ' (still Awaiting Approval)' : ''),
            $choice->xero_contact_id === null ? null : 'Xero contact: '.$choice->xero_contact_id,
            'Buyer: '.($choice->buyer()->name ?? 'unknown').' ('.$choice->buyer_kind.')',
            'ID type: '.($choice->id_type ?? 'unknown').', TIN ending '.($choice->tin_last4 ?? '????'),
        ];

        if ($sync !== null && $sync->hasDifferences()) {
            $lines[] = '';
            $lines[] = 'Not changed on the contact, because the contact rules leave them to you:';

            foreach ($sync->differences as $field => [$have, $want]) {
                $lines[] = in_array($field, ['TaxNumber', 'CompanyNumber'], true)
                    ? "  {$field}: on file {$have}, given {$want}"
                    : "  {$field}: differs from what the buyer gave";
            }
        }

        $body = implode("\n", array_filter($lines, static fn (?string $line): bool => $line !== null));

        try {
            Mail::raw($body, static function ($message) use ($to): void {
                $message->to($to)->subject('E-invoice: action needed');
            });
        } catch (Throwable $e) {
            report($e);
        }
    }
}
