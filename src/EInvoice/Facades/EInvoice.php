<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\EInvoice\Facades;

use Illuminate\Support\Facades\Facade;
use Peoplelogy\XeroBridge\EInvoice\EInvoice as EInvoiceService;

/**
 * @method static \Peoplelogy\XeroBridge\EInvoice\Models\EInvoiceChoice choose(\Illuminate\Database\Eloquent\Model $sale, \Peoplelogy\XeroBridge\Contacts\BuyerDetails $buyer, string $kind = 'individual', ?string $connection = null)
 * @method static \Peoplelogy\XeroBridge\EInvoice\Models\EInvoiceChoice decline(\Illuminate\Database\Eloquent\Model $sale, string $kind = 'individual', ?string $connection = null)
 * @method static \Peoplelogy\XeroBridge\EInvoice\Models\EInvoiceChoice|null for(\Illuminate\Database\Eloquent\Model $sale)
 * @method static \Peoplelogy\XeroBridge\EInvoice\Models\EInvoiceChoice|null saleMade(\Illuminate\Database\Eloquent\Model $sale, \DateTimeInterface $at, ?string $xeroInvoiceId = null, ?string $xeroContactId = null, bool $held = false)
 * @method static \Peoplelogy\XeroBridge\Contacts\ContactSync syncContact(\Peoplelogy\XeroBridge\EInvoice\Models\EInvoiceChoice $choice, ?\Peoplelogy\XeroBridge\Contacts\ContactSettings $settings = null)
 * @method static bool acceptsLateRequest(\Illuminate\Database\Eloquent\Model $sale, ?\DateTimeInterface $now = null)
 * @method static string|null enquiryLine(?string $locale = null)
 * @method static string classificationFor(?string $itemCode)
 * @method static string retry(\Peoplelogy\XeroBridge\EInvoice\Models\EInvoiceChoice $choice, bool $dryRun = false)
 *
 * @see EInvoiceService
 */
class EInvoice extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return EInvoiceService::class;
    }
}
