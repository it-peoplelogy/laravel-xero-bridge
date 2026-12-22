<?php

declare(strict_types=1);

use Peoplelogy\XeroBridge\EInvoice\Classification;
use Peoplelogy\XeroBridge\EInvoice\Facades\EInvoice;

it('gives Others and Consolidated when nothing is set', function () {
    $codes = Classification::fromConfig([]);

    expect($codes->default())->toBe('022')
        ->and($codes->consolidated())->toBe('004')
        ->and($codes->forItem('ANYTHING'))->toBe('022')
        ->and($codes->forItem(null))->toBe('022')
        ->and($codes->items())->toBe([]);
});

it('reads the item map from the env form, whatever the case or spacing', function () {
    $codes = Classification::fromConfig(['items' => ' workshop = 010 , BOOK=022,,']);

    expect($codes->items())->toBe(['WORKSHOP' => '010', 'BOOK' => '022'])
        ->and($codes->forItem('Workshop'))->toBe('010')
        ->and($codes->forItem(' book '))->toBe('022');
});

it('reads the item map from an array in a published config', function () {
    $codes = Classification::fromConfig(['default' => '011', 'items' => ['ws-1' => '010']]);

    expect($codes->forItem('WS-1'))->toBe('010')
        ->and($codes->forItem('other'))->toBe('011');
});

it('keeps the default for a code that is not three digits, and says so', function () {
    $codes = Classification::fromConfig(['default' => '22', 'consolidated' => 'Consolidated', 'items' => 'A=010,B=Others']);
    $rows = $codes->describe();

    expect($codes->default())->toBe('022')
        ->and($codes->consolidated())->toBe('004')
        ->and($codes->items())->toBe(['A' => '010'])
        ->and($rows['default']['state'])->toBe('not_understood')
        ->and($rows['consolidated']['state'])->toBe('not_understood')
        // One pair dropped is enough to flag the line.
        ->and($rows['items']['state'])->toBe('not_understood')
        ->and($rows['items']['value'])->toBe('1 item(s)');
});

it('reports every setting as default when none is set', function () {
    foreach (Classification::fromConfig([])->describe() as $row) {
        expect($row['state'])->toBe('default');
    }
});

it('is read from config through the facade', function () {
    config()->set('myinvois.einvoice.classification.items', 'WORKSHOP=010');

    expect(EInvoice::classificationFor('workshop'))->toBe('010')
        ->and(EInvoice::classificationFor('book'))->toBe('022');
});
