<?php

declare(strict_types=1);

use Peoplelogy\XeroBridge\MyInvois\TinCheckerSettings;

/*
| The TIN checker's three settings, read the way every new setting is: a
| missing, blank or mistyped value ends on the documented default.
*/

it('uses its defaults when the host set nothing', function (?array $raw) {
    $settings = TinCheckerSettings::fromConfig($raw);

    expect($settings->checkFormat())->toBeTrue()
        ->and($settings->checkGeneralTins())->toBeFalse()
        ->and($settings->reuseVerdictDays())->toBe(0)
        ->and(array_column($settings->describe(), 'state'))->toBe(['default', 'default', 'default']);
})->with([
    'an empty block' => [[]],
    'blank values' => [['check_format' => '', 'check_general_tins' => ' ', 'reuse_verdict_days' => '']],
]);

it('reads the values hosts write, cast or not', function () {
    $settings = TinCheckerSettings::fromConfig([
        'check_format' => 'off',
        'check_general_tins' => true,
        'reuse_verdict_days' => '30',
    ]);

    expect($settings->checkFormat())->toBeFalse()
        ->and($settings->checkGeneralTins())->toBeTrue()
        ->and($settings->reuseVerdictDays())->toBe(30)
        ->and(array_column($settings->describe(), 'state'))->toBe(['set', 'set', 'set']);
});

it('uses the default for a value it does not understand, and says so', function () {
    $settings = TinCheckerSettings::fromConfig(['check_format' => 'maybe', 'reuse_verdict_days' => 'a month']);
    $described = $settings->describe();

    expect($settings->checkFormat())->toBeTrue()
        ->and($settings->reuseVerdictDays())->toBe(0)
        ->and($described['check_format']['state'])->toBe('not_understood')
        ->and($described['check_format']['env'])->toBe('MYINVOIS_CHECK_FORMAT')
        ->and($described['reuse_verdict_days']['state'])->toBe('not_understood')
        ->and($described['check_general_tins']['state'])->toBe('default');
});

it('keeps the reuse window between 0 and ten years', function () {
    expect(TinCheckerSettings::fromConfig(['reuse_verdict_days' => '-5'])->reuseVerdictDays())->toBe(0)
        ->and(TinCheckerSettings::fromConfig(['reuse_verdict_days' => 99999])->reuseVerdictDays())->toBe(3650);
});

it('reads the config block when given none', function () {
    config()->set('myinvois.tin_checker.check_general_tins', 'yes');

    expect(TinCheckerSettings::fromConfig()->checkGeneralTins())->toBeTrue();
});

it('says when a reuse window cannot take effect without the verdict record', function () {
    $settings = TinCheckerSettings::fromConfig(['reuse_verdict_days' => '30']);

    expect($settings->inert(auditEnabled: false))->toBe([
        'MYINVOIS_REUSE_VERDICT_DAYS=30 has no effect while MYINVOIS_AUDIT is off: a verdict is reused from '
        .'that record, so every TIN check asks LHDN.',
    ])
        ->and($settings->inert(auditEnabled: true))->toBe([])
        ->and(TinCheckerSettings::fromConfig([])->inert(auditEnabled: false))->toBe([]);
});
