<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Schema;

/**
 * Every index the published migrations create has a name MySQL will take.
 *
 * MySQL and MariaDB refuse an identifier longer than 64 characters, and the
 * name Laravel generates for an unnamed index is the table and every column
 * joined together. SQLite, which this suite runs on, has no limit at all -- so
 * 1.9.0 shipped an einvoice_choices index whose generated name was 66
 * characters, every test here passed, and the migration failed on the first
 * MySQL application that ran it.
 *
 * The base TestCase has already run every migration, so the names checked are
 * the ones a consumer's database would be given.
 */
it('names every index within the 64 characters MySQL allows', function () {
    $tables = ['xero_connections', 'xero_webhook_events', 'xero_write_records', 'xero_api_calls', 'myinvois_validations', 'myinvois_validation_history', 'einvoice_choices'];

    $tooLong = [];

    foreach ($tables as $table) {
        expect(Schema::hasTable($table))->toBeTrue("{$table} should have been migrated");

        foreach (Schema::getIndexes($table) as $index) {
            if (mb_strlen($index['name']) > 64) {
                $tooLong[] = $index['name'].' ('.mb_strlen($index['name']).')';
            }
        }
    }

    expect($tooLong)->toBe([]);
});

it('gives the e-invoice retry index a short name of its own', function () {
    $names = array_column(Schema::getIndexes('einvoice_choices'), 'name');

    expect($names)->toContain('einvoice_choices_retry_index');
});
