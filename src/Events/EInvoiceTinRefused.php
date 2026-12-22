<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Peoplelogy\XeroBridge\EInvoice\Models\EInvoiceChoice;

/**
 * LHDN refused, on a retry, a TIN it could not check when the buyer gave it.
 * The buyer has usually paid by now, so the seller has to reach them or
 * invoice them without it.
 */
class EInvoiceTinRefused
{
    use Dispatchable;

    public function __construct(public readonly EInvoiceChoice $choice) {}
}
