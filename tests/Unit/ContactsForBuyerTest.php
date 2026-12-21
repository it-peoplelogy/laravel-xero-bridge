<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Peoplelogy\XeroBridge\Contacts\BuyerDetails;
use Peoplelogy\XeroBridge\Contacts\ContactSettings;
use Peoplelogy\XeroBridge\Exceptions\XeroValidationException;
use Peoplelogy\XeroBridge\Facades\XeroBridge;
use Peoplelogy\XeroBridge\MyInvois\IdType;
use Peoplelogy\XeroBridge\Resources\Contacts;

beforeEach(fn () => connection());

/** Xero's answer when a contact name is already held by another contact. */
function buyerNameTaken(string $name): array
{
    return [
        'ErrorNumber' => 10,
        'Type' => 'ValidationException',
        'Message' => 'A validation exception occurred',
        'Elements' => [['ValidationErrors' => [[
            'Message' => "The contact name {$name} is already assigned to another contact. The contact name must be unique across all active contacts.",
        ]]]],
    ];
}

/** @return list<string> the Name of every contact PUT to Xero, in order */
function buyerNamesTried(): array
{
    return Http::recorded()
        ->filter(fn (array $pair) => $pair[0]->method() === 'PUT')
        ->map(fn (array $pair) => $pair[0]->data()['Contacts'][0]['Name'] ?? null)
        ->values()
        ->all();
}

function aBuyer(array $overrides = []): BuyerDetails
{
    return new BuyerDetails(...array_merge([
        'name' => 'Ahmad bin Ali',
        'email' => 'ahmad@example.com',
        'tin' => 'IG12345678090',
        'idType' => IdType::NRIC,
        'idValue' => '900101145678',
    ], $overrides));
}

/*
|--------------------------------------------------------------------------
| createForBuyer
|--------------------------------------------------------------------------
*/

it('creates the contact under the buyer\'s own name, with their details where an e-invoice reads them', function () {
    Http::fake(['api.xero.com/*' => Http::response(['Contacts' => [['ContactID' => 'c-1', 'Name' => 'Ahmad bin Ali']]])]);

    expect(XeroBridge::contacts()->createForBuyer(aBuyer())['ContactID'])->toBe('c-1');

    Http::assertSent(function (Request $r) {
        $contact = $r->data()['Contacts'][0] ?? [];

        return $r->method() === 'PUT'
            && $contact['Name'] === 'Ahmad bin Ali'
            && $contact['TaxNumber'] === 'IG12345678090'
            && $contact['CompanyNumber'] === 'NRIC900101145678'
            && $contact['EmailAddress'] === 'ahmad@example.com';
    });
});

it('adds the email when another contact already has the name, by default', function () {
    Http::fake(['api.xero.com/*' => Http::sequence()
        ->push(buyerNameTaken('Ahmad bin Ali'), 400)
        ->push(['Contacts' => [['ContactID' => 'c-2']]], 200)]);

    expect(XeroBridge::contacts()->createForBuyer(aBuyer())['ContactID'])->toBe('c-2')
        ->and(buyerNamesTried())->toBe(['Ahmad bin Ali', 'Ahmad bin Ali (ahmad@example.com)']);
});

it('falls back to a number when the name with the email is taken too', function () {
    Http::fake(['api.xero.com/*' => Http::sequence()
        ->push(buyerNameTaken('Ahmad bin Ali'), 400)
        ->push(buyerNameTaken('Ahmad bin Ali (ahmad@example.com)'), 400)
        ->push(['Contacts' => [['ContactID' => 'c-3']]], 200)]);

    XeroBridge::contacts()->createForBuyer(aBuyer());

    expect(buyerNamesTried())->toBe([
        'Ahmad bin Ali', 'Ahmad bin Ali (ahmad@example.com)', 'Ahmad bin Ali (2)',
    ]);
});

it('goes straight to a number for a buyer with no email', function () {
    Http::fake(['api.xero.com/*' => Http::sequence()
        ->push(buyerNameTaken('Ahmad bin Ali'), 400)
        ->push(['Contacts' => [['ContactID' => 'c-4']]], 200)]);

    XeroBridge::contacts()->createForBuyer(aBuyer(['email' => null]));

    expect(buyerNamesTried())->toBe(['Ahmad bin Ali', 'Ahmad bin Ali (2)']);
});

it('uses only numbers when the setting says number', function () {
    config()->set('xero-bridge.contacts.name_clash', 'number');

    Http::fake(['api.xero.com/*' => Http::sequence()
        ->push(buyerNameTaken('Ahmad bin Ali'), 400)
        ->push(['Contacts' => [['ContactID' => 'c-5']]], 200)]);

    XeroBridge::contacts()->createForBuyer(aBuyer());

    expect(buyerNamesTried())->toBe(['Ahmad bin Ali', 'Ahmad bin Ali (2)']);
});

it('gives Xero\'s own error when the setting is off', function () {
    config()->set('xero-bridge.contacts.name_clash', 'off');

    Http::fake(['api.xero.com/*' => Http::response(buyerNameTaken('Ahmad bin Ali'), 400)]);

    expect(fn () => XeroBridge::contacts()->createForBuyer(aBuyer()))
        ->toThrow(XeroValidationException::class, 'already assigned');

    expect(buyerNamesTried())->toBe(['Ahmad bin Ali']);
});

it('uses the default when the setting is blank or mistyped', function (string $raw) {
    config()->set('xero-bridge.contacts.name_clash', $raw);

    Http::fake(['api.xero.com/*' => Http::sequence()
        ->push(buyerNameTaken('Ahmad bin Ali'), 400)
        ->push(['Contacts' => [['ContactID' => 'c-6']]], 200)]);

    XeroBridge::contacts()->createForBuyer(aBuyer());

    expect(buyerNamesTried()[1])->toBe('Ahmad bin Ali (ahmad@example.com)');
})->with(['blank' => [''], 'mistyped' => ['emial']]);

it('stops at the highest number and throws Xero\'s refusal', function () {
    config()->set('xero-bridge.contacts.name_clash', 'number');
    config()->set('xero-bridge.contacts.name_clash_max', '3');

    Http::fake(['api.xero.com/*' => Http::response(buyerNameTaken('Ahmad bin Ali'), 400)]);

    expect(fn () => XeroBridge::contacts()->createForBuyer(aBuyer()))->toThrow(XeroValidationException::class);

    expect(buyerNamesTried())->toBe(['Ahmad bin Ali', 'Ahmad bin Ali (2)', 'Ahmad bin Ali (3)']);
});

it('throws at once when Xero refuses something other than the name', function () {
    Http::fake(['api.xero.com/*' => Http::response([
        'Elements' => [['ValidationErrors' => [['Message' => 'Email address must be valid.']]]],
    ], 400)]);

    expect(fn () => XeroBridge::contacts()->createForBuyer(aBuyer()))
        ->toThrow(XeroValidationException::class, 'Email address');

    Http::assertSentCount(1);
});

it('shortens the name, never the suffix, to stay inside Xero\'s 255 characters', function () {
    $long = str_repeat('Panjang ', 40);
    $names = Contacts::namesFor(
        aBuyer(['name' => $long]),
        ContactSettings::fromConfig([]),
    );

    foreach ($names as $name) {
        expect(mb_strlen($name))->toBeLessThanOrEqual(255)
            ->and($name)->not->toContain('  ');
    }

    expect($names[1])->toEndWith(' (ahmad@example.com)')
        ->and($names[2])->toEndWith(' (2)');
});

/*
|--------------------------------------------------------------------------
| updateForBuyer
|--------------------------------------------------------------------------
*/

it('updates a contact\'s details but never its name', function () {
    Http::fake(['api.xero.com/*' => Http::response(['Contacts' => [['ContactID' => 'c-1']]])]);

    XeroBridge::contacts()->updateForBuyer('c-1', aBuyer());

    Http::assertSent(function (Request $r) {
        $contact = $r->data()['Contacts'][0] ?? [];

        return $r->method() === 'POST'
            && str_contains($r->url(), 'Contacts/c-1')
            && ! array_key_exists('Name', $contact)
            && $contact['TaxNumber'] === 'IG12345678090';
    });
});

it('writes only what the contact has blank when asked to', function () {
    Http::fake(['api.xero.com/*' => Http::sequence()
        ->push(['Contacts' => [[
            'ContactID' => 'c-1',
            'Name' => 'Ahmad bin Ali',
            'TaxNumber' => 'IG99999999999',
            'EmailAddress' => '',
            // A MOBILE does not make the DEFAULT phone filled.
            'Phones' => [['PhoneType' => 'MOBILE', 'PhoneNumber' => '0123']],
        ]]], 200)
        ->push(['Contacts' => [['ContactID' => 'c-1']]], 200)]);

    XeroBridge::contacts()->updateForBuyer('c-1', aBuyer(['phone' => '+60123456789']), onlyBlanks: true);

    Http::assertSent(function (Request $r) {
        if ($r->method() !== 'POST') {
            return false;
        }

        $contact = $r->data()['Contacts'][0] ?? [];

        // Finance's TIN stays; the empty email and the missing DEFAULT phone are filled.
        return ! array_key_exists('TaxNumber', $contact)
            && $contact['EmailAddress'] === 'ahmad@example.com'
            && $contact['Phones'] === [['PhoneType' => 'DEFAULT', 'PhoneNumber' => '+60123456789']];
    });
});

it('writes nothing when the contact already has everything', function () {
    Http::fake(['api.xero.com/*' => Http::response(['Contacts' => [[
        'ContactID' => 'c-1',
        'EmailAddress' => 'someone@else.example',
        'TaxNumber' => 'IG99999999999',
        'CompanyNumber' => 'NRIC900101145678',
    ]]])]);

    $contact = XeroBridge::contacts()->updateForBuyer('c-1', aBuyer(), onlyBlanks: true);

    expect($contact['ContactID'])->toBe('c-1');

    Http::assertNotSent(fn (Request $r) => $r->method() === 'POST');
});

/*
|--------------------------------------------------------------------------
| findOrCreateForBuyer
|--------------------------------------------------------------------------
*/

it('returns the contact with the buyer\'s email, without writing', function () {
    Http::fake(['api.xero.com/*' => Http::response(['Contacts' => [['ContactID' => 'c-mine']]])]);

    expect(XeroBridge::contacts()->findOrCreateForBuyer(aBuyer())['ContactID'])->toBe('c-mine');

    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $r) => in_array($r->method(), ['POST', 'PUT'], true));
});

it('never takes a contact with the same name for the buyer', function () {
    // No contact has this email. Another person's contact has this name.
    Http::fake(['api.xero.com/*' => Http::sequence()
        ->push(['Contacts' => []], 200)
        ->push(buyerNameTaken('Ahmad bin Ali'), 400)
        ->push(['Contacts' => [['ContactID' => 'c-new']]], 200)]);

    expect(XeroBridge::contacts()->findOrCreateForBuyer(aBuyer())['ContactID'])->toBe('c-new');

    Http::assertNotSent(fn (Request $r) => str_contains(urldecode($r->url()), 'Name=="'));
    expect(buyerNamesTried())->toBe(['Ahmad bin Ali', 'Ahmad bin Ali (ahmad@example.com)']);
});

it('creates a contact for a buyer with no email, without looking anything up', function () {
    Http::fake(['api.xero.com/*' => Http::response(['Contacts' => [['ContactID' => 'c-7']]])]);

    XeroBridge::contacts()->findOrCreateForBuyer(aBuyer(['email' => null]));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => $r->method() === 'PUT');
});
