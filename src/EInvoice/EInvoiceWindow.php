<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\EInvoice;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Peoplelogy\XeroBridge\Support\Clock;

/**
 * Until when a buyer may ask for an e-invoice of their own, counted from the
 * sale.
 *
 * By default that is the end of the calendar month the sale was made in, on
 * the configured clock (Malaysian time unless set). Individual e-invoices
 * left unasked by then go into the seller's consolidated e-invoice for that
 * month, which is why the month, and not a number of hours, is the usual
 * limit. EINVOICE_WINDOW=hours or earlier set a number of hours instead or as
 * well, for an app whose own rule is shorter.
 *
 * "The sale" is the moment the app names: the payment for a sale paid at once,
 * the invoice for one invoiced and paid later. The window is the BUYER'S: it
 * bounds when a request may be made, not how long the seller has to process
 * one made in time.
 */
final class EInvoiceWindow
{
    private function __construct(
        public readonly CarbonImmutable $saleAt,
        public readonly CarbonImmutable $closesAt,
    ) {}

    public static function from(DateTimeInterface $saleAt, ?EInvoiceSettings $settings = null): self
    {
        $settings ??= EInvoiceSettings::fromConfig();
        $sale = CarbonImmutable::instance($saleAt)->setTimezone($settings->timezone());

        $monthEnd = $sale->endOfMonth();
        $hours = $sale->addHours($settings->windowHours());

        $closes = match ($settings->window()) {
            EInvoiceSettings::HOURS => $hours,
            EInvoiceSettings::EARLIER => $hours->lessThan($monthEnd) ? $hours : $monthEnd,
            default => $monthEnd,
        };

        return new self($sale, $closes);
    }

    public function isOpen(?DateTimeInterface $now = null): bool
    {
        $now = CarbonImmutable::instance($now ?? Clock::now());

        return $now->lessThanOrEqualTo($this->closesAt);
    }

    /**
     * The deadline as the buyer is told it, with its offset, so a page in any
     * timezone shows the same moment: "2026-12-31T23:59:59+08:00".
     */
    public function closesAtIso(): string
    {
        return $this->closesAt->toIso8601String();
    }

    /** @return array{sale_at: string, closes_at: string, open: bool} */
    public function toArray(?DateTimeInterface $now = null): array
    {
        return [
            'sale_at' => $this->saleAt->toIso8601String(),
            'closes_at' => $this->closesAtIso(),
            'open' => $this->isOpen($now),
        ];
    }
}
