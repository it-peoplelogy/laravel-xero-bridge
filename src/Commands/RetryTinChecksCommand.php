<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Commands;

use Illuminate\Console\Command;
use Peoplelogy\XeroBridge\EInvoice\EInvoice;
use Peoplelogy\XeroBridge\EInvoice\Models\EInvoiceChoice;
use Peoplelogy\XeroBridge\Support\TableGuard;

/**
 * Ask LHDN again about every TIN it could not check when the buyer gave it,
 * until it answers or the buyer's window closes.
 *
 * Schedule it at least as often as EINVOICE_RETRY_EVERY_MINUTES (15 by
 * default); a run between two due times asks nothing. Most runs find nothing,
 * which costs one query and no call to LHDN.
 */
class RetryTinChecksCommand extends Command
{
    protected $signature = 'myinvois:retry-tin-checks
        {--dry-run : List what is due and what would be given up, and ask LHDN nothing}';

    protected $description = 'Re-check e-invoice TINs LHDN could not answer, until each buyer\'s window closes';

    public function handle(EInvoice $einvoice, TableGuard $tables): int
    {
        $table = (string) config('myinvois.einvoice.table', 'einvoice_choices');

        if (! $tables->has(config('myinvois.database.connection'), $table, 'myinvois-migrations')) {
            $this->info("No {$table} table: publish and run the myinvois-migrations to record e-invoice choices.");

            return self::SUCCESS;
        }

        $dryRun = (bool) $this->option('dry-run');
        $due = EInvoiceChoice::query()->dueForRetry()->orderBy('id')->get();

        if ($due->isEmpty()) {
            $this->info('No TIN check is waiting on LHDN.');

            return self::SUCCESS;
        }

        $counts = [];

        foreach ($due as $choice) {
            $outcome = $einvoice->retry($choice, $dryRun);
            $counts[$outcome] = ($counts[$outcome] ?? 0) + 1;

            $this->line(sprintf('%s #%s  %s', class_basename($choice->sale_type), $choice->sale_id, $outcome));
        }

        ksort($counts);
        $this->info(implode(', ', array_map(
            static fn (string $outcome, int $n): string => "{$n} {$outcome}",
            array_keys($counts),
            $counts,
        )).($dryRun ? ' (dry run: nothing was sent to LHDN, Xero or anyone)' : ''));

        return self::SUCCESS;
    }
}
