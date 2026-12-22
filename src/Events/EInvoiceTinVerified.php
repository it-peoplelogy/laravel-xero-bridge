<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Peoplelogy\XeroBridge\EInvoice\Models\EInvoiceChoice;

/**
 * LHDN accepted a TIN it could not check when the buyer gave it. If the
 * sale's invoice was held, it has been approved already unless
 * EINVOICE_APPROVE_WHEN_VERIFIED is off, in which case approving it is the
 * listener's job.
 */
class EInvoiceTinVerified
{
    use Dispatchable;

    public function __construct(public readonly EInvoiceChoice $choice) {}
}
