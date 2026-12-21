<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Peoplelogy\XeroBridge\MyInvois\Facades\MyInvois;
use Peoplelogy\XeroBridge\MyInvois\IdType;
use Peoplelogy\XeroBridge\MyInvois\TinCheck;

/*
| MyInvois::check(): validate() for a form. Never throws, refuses what cannot
| be a TIN without spending a request, knows the general TINs, and says why.
*/

beforeEach(function () {
    config()->set('myinvois.enabled', true);
    config()->set('myinvois.environment', 'sandbox');
    config()->set('myinvois.client_id', 'test-myinvois-client-id');
    config()->set('myinvois.client_secret', 'test-myinvois-client-secret');
});

/** The token call plus whatever LHDN's validate call should answer. */
function tinCheckLhdn(int $status = 200, array $body = [], array $headers = []): void
{
    Http::fake([
        'https://preprod-api.myinvois.hasil.gov.my/connect/token' => Http::response([
            'access_token' => 'lhdn-access-token',
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ]),
        'https://preprod-api.myinvois.hasil.gov.my/api/v1.0/taxpayer/validate/*' => Http::response($body, $status, $headers),
    ]);
}

function tinCheckAskedLhdn(): bool
{
    return Http::recorded()->contains(fn (array $pair) => str_contains($pair[0]->url(), '/taxpayer/validate/'));
}

/*
|--------------------------------------------------------------------------
| LHDN's answer
|--------------------------------------------------------------------------
*/

it('is valid when LHDN holds the pair, and keeps what was checked', function () {
    tinCheckLhdn(200);

    $check = MyInvois::check(' c2584-5632020 ', 'brn', '2019-0123-4567');

    expect($check->status)->toBe(TinCheck::VALID)
        ->and($check->accepted())->toBeTrue()
        ->and($check->tin)->toBe('C25845632020')
        ->and($check->idValue)->toBe('201901234567')
        ->and($check->checkedAt)->not->toBeNull();

    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'validate/C25845632020')
        && str_contains($r->url(), 'idValue=201901234567'));
});

it('is invalid, not_matched, when LHDN says no', function () {
    tinCheckLhdn(404);

    $check = MyInvois::check('IG12345678090', IdType::NRIC, '900101145678');

    expect($check->status)->toBe(TinCheck::INVALID)
        ->and($check->reason)->toBe(TinCheck::NOT_MATCHED)
        ->and($check->accepted())->toBeFalse()
        ->and($check->retryable())->toBeFalse();
});

/*
|--------------------------------------------------------------------------
| Refused without asking LHDN
|--------------------------------------------------------------------------
*/

it('refuses what cannot be a TIN, without spending a request', function (string $tin, string $type, string $id, string $reason) {
    tinCheckLhdn(200);

    $check = MyInvois::check($tin, $type, $id);

    expect($check->status)->toBe(TinCheck::INVALID)
        ->and($check->reason)->toBe($reason)
        ->and(tinCheckAskedLhdn())->toBeFalse();
})->with([
    'an IC number in the TIN box' => ['900101145678', 'NRIC', '900101145678', TinCheck::TIN_FORMAT],
    'an NRIC with no real date' => ['IG12345678090', 'NRIC', '901345145678', TinCheck::ID_FORMAT],
    'an old SSM number' => ['C12345678090', 'BRN', '1234567-X', TinCheck::BRN_OLD_FORMAT],
    'a company TIN with an IC' => ['C12345678090', 'NRIC', '900101145678', TinCheck::ID_MISMATCH],
    'the foreign supplier\'s general TIN' => ['EI00000000030', 'PASSPORT', 'A1234567', TinCheck::GENERAL_TIN_NOT_BUYER],
    'a general TIN with the wrong identifier' => ['EI00000000010', 'PASSPORT', 'A1234567', TinCheck::GENERAL_TIN_MISMATCH],
    'an unknown identifier type' => ['IG12345678090', 'DRIVING', 'X1', TinCheck::ID_FORMAT],
]);

it('sends everything to LHDN when the format checks are off', function () {
    config()->set('myinvois.tin_checker.check_format', 'false');
    tinCheckLhdn(404);

    $check = MyInvois::check('900101145678', 'NRIC', '900101145678');

    expect($check->reason)->toBe(TinCheck::NOT_MATCHED)
        ->and(tinCheckAskedLhdn())->toBeTrue();
});

it('keeps the format checks on when the setting is blank or mistyped', function (string $raw) {
    config()->set('myinvois.tin_checker.check_format', $raw);
    tinCheckLhdn(200);

    expect(MyInvois::check('900101145678', 'NRIC', '900101145678')->reason)->toBe(TinCheck::TIN_FORMAT);
})->with(['blank' => [''], 'mistyped' => ['ture']]);

/*
|--------------------------------------------------------------------------
| General TINs
|--------------------------------------------------------------------------
*/

it('accepts a general TIN with an identifier it takes, without asking LHDN', function (string $tin, string $type, string $id, string $for) {
    tinCheckLhdn(200);

    $check = MyInvois::check($tin, $type, $id);

    expect($check->status)->toBe(TinCheck::GENERAL)
        ->and($check->reason)->toBe($for)
        ->and($check->accepted())->toBeTrue()
        ->and(tinCheckAskedLhdn())->toBeFalse();
})->with([
    'a Malaysian individual' => ['EI00000000010', 'NRIC', '900101-14-5678', TinCheck::GENERAL_INDIVIDUAL],
    'a foreign individual' => ['EI00000000020', 'PASSPORT', 'A1234567', TinCheck::GENERAL_FOREIGN],
    'a foreign company' => ['EI00000000020', 'BRN', 'NA', TinCheck::GENERAL_FOREIGN],
    'a government body' => ['EI00000000040', 'BRN', 'KKM-001', TinCheck::GENERAL_GOVERNMENT],
]);

it('refuses a foreign company with a Malaysian registration number on the foreign general TIN', function () {
    expect(MyInvois::check('EI00000000020', 'BRN', '202001012345')->reason)->toBe(TinCheck::ID_FORMAT);
});

it('asks LHDN about a general TIN when told to, and still calls it general', function () {
    config()->set('myinvois.tin_checker.check_general_tins', 'true');
    tinCheckLhdn(200);

    $check = MyInvois::check('EI00000000010', 'NRIC', '900101145678');

    expect($check->status)->toBe(TinCheck::GENERAL)
        ->and(tinCheckAskedLhdn())->toBeTrue();
});

/*
|--------------------------------------------------------------------------
| LHDN could not be asked
|--------------------------------------------------------------------------
*/

it('is unavailable, not invalid, when MyInvois is switched off', function () {
    config()->set('myinvois.enabled', false);

    $check = MyInvois::check('IG12345678090', 'NRIC', '900101145678');

    expect($check->status)->toBe(TinCheck::UNAVAILABLE)
        ->and($check->reason)->toBe(TinCheck::DISABLED)
        ->and($check->retryable())->toBeFalse();

    Http::assertNothingSent();
});

it('is unavailable and retryable when LHDN rate-limits', function () {
    tinCheckLhdn(429, [], ['Retry-After' => '30']);

    $check = MyInvois::check('IG12345678090', 'NRIC', '900101145678');

    expect($check->status)->toBe(TinCheck::UNAVAILABLE)
        ->and($check->reason)->toBe(TinCheck::RATE_LIMITED)
        ->and($check->retryable())->toBeTrue();
});

it('is unavailable and retryable when LHDN fails, and never throws', function () {
    tinCheckLhdn(500, ['error' => 'boom']);

    $check = MyInvois::check('IG12345678090', 'NRIC', '900101145678');

    expect($check->status)->toBe(TinCheck::UNAVAILABLE)
        ->and($check->reason)->toBe(TinCheck::LHDN_ERROR)
        ->and($check->retryable())->toBeTrue();
});

it('keeps the TIN and the identifier out of what it hands to logs', function () {
    tinCheckLhdn(404);

    $array = MyInvois::check('IG12345678090', 'NRIC', '900101145678')->toArray();

    expect(json_encode($array))->not->toContain('900101145678')
        ->not->toContain('IG12345678090');
});
