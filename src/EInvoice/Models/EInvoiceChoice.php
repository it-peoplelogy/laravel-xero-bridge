<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\EInvoice\Models;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Peoplelogy\XeroBridge\Contacts\BuyerDetails;
use Peoplelogy\XeroBridge\EInvoice\EInvoiceSettings;
use Peoplelogy\XeroBridge\EInvoice\EInvoiceWindow;
use Peoplelogy\XeroBridge\MyInvois\IdType;
use Peoplelogy\XeroBridge\MyInvois\TinCheck;
use Peoplelogy\XeroBridge\Support\Clock;

/**
 * One sale's e-invoice choice. Made and changed through EInvoice, never by
 * hand: the retry reads these columns as its own state.
 *
 * SECURITY. `details` holds the buyer's ID number and is encrypted. Do not add
 * an activity-log trait or anything else that snapshots attributes: it would
 * write the decrypted details somewhere they are not protected. `details` is
 * hidden from toArray() and JSON for the same reason.
 *
 * @property int $id
 * @property string|null $connection
 * @property string $sale_type
 * @property string $sale_id
 * @property bool $wants_einvoice
 * @property CarbonImmutable $decided_at
 * @property string $buyer_kind
 * @property array<string, mixed>|null $details
 * @property string|null $id_type
 * @property string|null $tin_last4
 * @property string|null $tin_status
 * @property string|null $tin_reason
 * @property CarbonImmutable|null $tin_checked_at
 * @property int $attempts
 * @property CarbonImmutable|null $next_attempt_at
 * @property CarbonImmutable|null $retry_until
 * @property CarbonImmutable|null $retry_stopped_at
 * @property string|null $retry_outcome
 * @property CarbonImmutable|null $sale_at
 * @property string|null $xero_contact_id
 * @property string|null $xero_invoice_id
 * @property bool $invoice_held
 */
class EInvoiceChoice extends Model
{
    public const INDIVIDUAL = 'individual';

    public const COMPANY = 'company';

    /** The retry stopped because LHDN accepted the TIN. */
    public const VERIFIED = 'verified';

    /** The retry stopped because LHDN refused the TIN. */
    public const REFUSED = 'refused';

    /** The retry stopped at the end of the window with no answer. */
    public const GAVE_UP = 'gave_up';

    protected $guarded = [];

    protected $hidden = ['details'];

    public function __construct(array $attributes = [])
    {
        parent::__construct($attributes);

        $this->setTable(config('myinvois.einvoice.table', 'einvoice_choices'));

        if ($connection = config('myinvois.database.connection')) {
            $this->setConnection($connection);
        }
    }

    protected function casts(): array
    {
        return [
            'wants_einvoice' => 'boolean',
            'details' => 'encrypted:array',
            'attempts' => 'integer',
            'invoice_held' => 'boolean',
            'decided_at' => 'immutable_datetime',
            'tin_checked_at' => 'immutable_datetime',
            'next_attempt_at' => 'immutable_datetime',
            'retry_until' => 'immutable_datetime',
            'retry_stopped_at' => 'immutable_datetime',
            'sale_at' => 'immutable_datetime',
        ];
    }

    /** The app's record of the sale. */
    public function sale(): MorphTo
    {
        return $this->morphTo('sale', 'sale_type', 'sale_id');
    }

    /** The buyer's details as given, or null when they wanted no e-invoice. */
    public function buyer(): ?BuyerDetails
    {
        return is_array($this->details) && $this->details !== [] ? BuyerDetails::fromArray($this->details) : null;
    }

    public function isCompany(): bool
    {
        return $this->buyer_kind === self::COMPANY;
    }

    /** LHDN accepted the TIN, as a real one or one of its general TINs. */
    public function tinAccepted(): bool
    {
        return in_array($this->tin_status, [TinCheck::VALID, TinCheck::GENERAL], true);
    }

    /** LHDN could not be asked, and the retry has not stopped. */
    public function awaitingRetry(): bool
    {
        return $this->tin_status === TinCheck::UNAVAILABLE && $this->retry_stopped_at === null;
    }

    /**
     * Whether the buyer may go on to pay: they wanted no e-invoice, their TIN
     * passed, or LHDN could not be asked and the app lets them pay anyway.
     * A refused TIN keeps them on the form, to correct it or untick the box.
     */
    public function canPay(?EInvoiceSettings $settings = null): bool
    {
        if (! $this->wants_einvoice || $this->tinAccepted()) {
            return true;
        }

        $settings ??= EInvoiceSettings::fromConfig();

        return $this->tin_status === TinCheck::UNAVAILABLE && $settings->proceedWhenUnavailable();
    }

    /**
     * Whether the sale's invoice should be raised as Awaiting Approval, to
     * wait for a TIN LHDN has not yet checked.
     */
    public function shouldHoldInvoice(?EInvoiceSettings $settings = null): bool
    {
        $settings ??= EInvoiceSettings::fromConfig();

        return $this->wants_einvoice && $this->awaitingRetry() && $settings->holdUnverified();
    }

    /** The buyer's window, once the app has said when the sale was made. */
    public function window(?EInvoiceSettings $settings = null): ?EInvoiceWindow
    {
        return $this->sale_at === null ? null : EInvoiceWindow::from($this->sale_at, $settings);
    }

    /** The ID number as a screen or email may show it, or null. */
    public function displayId(): ?string
    {
        $buyer = $this->buyer();

        if ($buyer?->idType === null || $buyer->idValue === null) {
            return null;
        }

        return $buyer->idType->display($buyer->idValue);
    }

    /** @param Builder<self> $query */
    public function scopeDueForRetry(Builder $query, ?CarbonImmutable $now = null): void
    {
        $query->where('tin_status', TinCheck::UNAVAILABLE)
            ->whereNull('retry_stopped_at')
            ->where(function (Builder $q) use ($now): void {
                $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', self::moment($now ?? Clock::now()));
            });
    }

    /**
     * A moment as this table must receive it: in the app's own timezone.
     *
     * Eloquent writes a date's wall-clock time and drops its offset, and
     * reads it back as the app's timezone; a value bound into a query is
     * formatted the same way. A moment in any other zone -- a deadline worked
     * out in Malaysian time, or "now" from a clock frozen in one, which is
     * what Carbon 2 hands back -- is hours out once stored, and the retry runs
     * early, late or never. Every write to this table, and every comparison
     * made in SQL, goes through here.
     */
    public static function moment(DateTimeInterface $at): CarbonImmutable
    {
        return CarbonImmutable::instance($at)->setTimezone((string) config('app.timezone', 'UTC'));
    }

    /** The id type as the enum, or null. */
    public function idType(): ?IdType
    {
        return $this->id_type === null ? null : IdType::tryFrom($this->id_type);
    }
}
