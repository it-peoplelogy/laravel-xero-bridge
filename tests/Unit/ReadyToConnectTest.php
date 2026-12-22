<?php

declare(strict_types=1);

use Peoplelogy\XeroBridge\Exceptions\XeroConfigurationException;
use Peoplelogy\XeroBridge\Facades\XeroBridge;

it('passes quietly when everything a connect needs is set', function () {
    XeroBridge::assertReadyToConnect();

    expect(true)->toBeTrue();
});

it('names the setting to fix when a connect could not start', function (string $key, mixed $value, string $named) {
    config(["xero-bridge.{$key}" => $value]);

    expect(fn () => XeroBridge::assertReadyToConnect())
        ->toThrow(XeroConfigurationException::class, $named);
})->with([
    'no client id' => ['client_id', null, 'XERO_CLIENT_ID'],
    'no client secret' => ['client_secret', '', 'XERO_CLIENT_SECRET'],
    'no offline_access' => ['scopes', 'openid accounting.invoices', 'offline_access'],
]);

it('asks the same question the connect route asks', function () {
    // An app that checks here and then hands over to the route must never
    // pass a setup the route would turn away, or the app's own message is
    // skipped and its admin meets the package's error page instead.
    config(['xero-bridge.client_id' => null]);

    $this->get('/xero/connect')->assertStatus(500);

    expect(fn () => XeroBridge::assertReadyToConnect())
        ->toThrow(XeroConfigurationException::class);
});
