<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Peoplelogy\XeroBridge\EInvoice\Models\EInvoiceChoice;

/**
 * The window closed with LHDN still unable to answer for a TIN. The retry
 * has stopped; a held invoice is still held, for the seller to decide on.
 */
class EInvoiceTinGaveUp
{
    use Dispatchable;

    public function __construct(public readonly EInvoiceChoice $choice) {}
}
