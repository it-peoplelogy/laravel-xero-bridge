<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Commands;

use Illuminate\Console\Command;
use Peoplelogy\XeroBridge\EInvoice\Classification;
use Peoplelogy\XeroBridge\EInvoice\EInvoiceSettings;
use Peoplelogy\XeroBridge\MyInvois\MyInvoisConfig;
use Peoplelogy\XeroBridge\MyInvois\TinCheckerSettings;
use Peoplelogy\XeroBridge\Support\Setting;
use Peoplelogy\XeroBridge\Support\TableGuard;

/**
 * The MyInvois side of the package, as this environment has it: switched on
 * or not, what is missing, and every setting with its default.
 *
 * A command of its own because xero-bridge:status reports on Xero alone: an
 * install that never turns MyInvois on must never see these settings there,
 * let alone a warning about them. Nothing here asks LHDN anything, and no
 * secret is printed -- only whether one is set.
 */
class MyInvoisStatusCommand extends Command
{
    protected $signature = 'myinvois:status
        {--json : Machine-readable output}';

    protected $description = 'Show whether MyInvois is set up, and every TIN check and e-invoice setting in use';

    public function handle(MyInvoisConfig $config, TableGuard $tables): int
    {
        $enabled = $config->enabled();
        $problems = $config->problems();
        $table = (string) config('myinvois.einvoice.table', 'einvoice_choices');
        $hasTable = $tables->has(config('myinvois.database.connection'), $table, 'myinvois-migrations');

        $settings = [
            'tin_checker' => TinCheckerSettings::fromConfig()->describe(),
            'einvoice' => EInvoiceSettings::fromConfig()->describe(),
            'classification' => Classification::fromConfig()->describe(),
        ];

        $warnings = [];

        foreach ($settings as $rows) {
            array_push($warnings, ...array_values(array_filter(array_map(Setting::warning(...), array_values($rows)))));
        }

        $notes = [
            ...TinCheckerSettings::fromConfig()->inert((bool) config('myinvois.audit.enabled', false)),
            ...EInvoiceSettings::fromConfig()->notes(),
        ];

        if (! $hasTable) {
            $notes[] = "No {$table} table: publish and run the myinvois-migrations to record buyers' e-invoice choices.";
        }

        if ($this->option('json')) {
            $this->line((string) json_encode([
                'enabled' => $enabled,
                'problems' => $problems,
                'einvoice_table' => $hasTable,
                'warnings' => $warnings,
                'notes' => $notes,
                'settings' => $settings,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        } else {
            $this->render($enabled, $problems, $warnings, $notes, $settings);
        }

        // Only a switched-on module with something missing fails: a host
        // that has not turned MyInvois on has nothing to fix.
        return $enabled && $problems !== [] ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  list<string>  $problems
     * @param  list<string>  $warnings
     * @param  list<string>  $notes
     * @param  array<string, array<string, array<string, mixed>>>  $settings
     */
    private function render(bool $enabled, array $problems, array $warnings, array $notes, array $settings): void
    {
        $this->line($enabled
            ? 'MyInvois is <info>on</info> ('.config('myinvois.environment', 'sandbox').').'
            : 'MyInvois is <comment>off</comment> (MYINVOIS_ENABLED). The settings below apply once it is on.');

        foreach ($problems as $problem) {
            $this->error($problem);
        }

        foreach ($warnings as $warning) {
            $this->warn($warning);
        }

        foreach ($notes as $note) {
            $this->line('Note: '.$note);
        }

        $lines = [];

        foreach ($settings as $rows) {
            foreach ($rows as $row) {
                $lines[] = [
                    $row['env'],
                    Setting::show($row['value']),
                    Setting::show($row['default']),
                    match ($row['state']) {
                        Setting::SET => 'set',
                        Setting::NOT_UNDERSTOOD => '<fg=yellow>not understood: default in use</>',
                        default => 'default',
                    },
                ];
            }
        }

        $this->newLine();
        $this->table(['Setting', 'In use', 'Default', 'State'], $lines);
    }
}
