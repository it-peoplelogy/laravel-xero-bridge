<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

/*
| myinvois:status: the MyInvois side, kept out of xero-bridge:status.
*/

function myinvoisStatusJson(): array
{
    Artisan::call('myinvois:status', ['--json' => true]);

    return json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
}

it('says MyInvois is off and still lists every setting with its default', function () {
    config()->set('myinvois.enabled', false);

    $this->artisan('myinvois:status')
        ->expectsOutputToContain('MyInvois is off')
        ->expectsOutputToContain('EINVOICE_WINDOW')
        ->expectsOutputToContain('EINVOICE_CLASSIFICATION_DEFAULT')
        ->expectsOutputToContain('MYINVOIS_REUSE_VERDICT_DAYS')
        ->assertSuccessful();
});

it('fails when MyInvois is on and a credential is missing, without printing the other', function () {
    config()->set('myinvois.enabled', true);
    config()->set('myinvois.client_id', 'test-myinvois-client-id');
    config()->set('myinvois.client_secret', null);

    $this->artisan('myinvois:status')
        ->expectsOutputToContain('MYINVOIS_CLIENT_SECRET')
        ->doesntExpectOutputToContain('test-myinvois-client-id')
        ->assertFailed();
});

it('warns about a setting it did not understand, and notes the missing table', function () {
    config()->set('myinvois.einvoice.window', 'fortnight');
    Schema::dropIfExists('einvoice_choices');

    $status = myinvoisStatusJson();

    expect($status['enabled'])->toBeFalse()
        ->and($status['settings'])->toHaveKeys(['tin_checker', 'einvoice', 'classification'])
        ->and($status['settings']['einvoice']['window']['state'])->toBe('not_understood')
        ->and(implode("\n", $status['warnings']))->toContain('EINVOICE_WINDOW')
        // The value itself is never repeated: it could be a key typed into the wrong line.
        ->and(implode("\n", $status['warnings']))->not->toContain('fortnight')
        ->and($status['einvoice_table'])->toBeFalse()
        ->and(implode("\n", $status['notes']))->toContain('myinvois-migrations');
});

it('shows whether the finance and enquiry emails are set, never the addresses', function () {
    config()->set('myinvois.einvoice.finance_email', 'finance@example.com');
    config()->set('myinvois.einvoice.enquiry_email', 'accounts@example.com');

    $this->artisan('myinvois:status')
        ->doesntExpectOutputToContain('finance@example.com')
        ->doesntExpectOutputToContain('accounts@example.com')
        ->assertSuccessful();
});
