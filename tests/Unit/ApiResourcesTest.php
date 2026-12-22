<?php

declare(strict_types=1);

use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Peoplelogy\XeroBridge\Exceptions\XeroValidationException;
use Peoplelogy\XeroBridge\Facades\XeroBridge;
use Peoplelogy\XeroBridge\MyInvois\IdType;
use Peoplelogy\XeroBridge\Resources\Contacts;

beforeEach(fn () => connection());

/** A Xero validation refusal, as Xero sends one. */
function apiRefusal(string $message = 'Already exists'): array
{
    return ['ErrorNumber' => 10, 'Type' => 'ValidationException', 'Message' => 'A validation exception occurred', 'Elements' => [[
        'ValidationErrors' => [['Message' => $message]],
    ]]];
}

/*
|--------------------------------------------------------------------------
| Contacts by code
|--------------------------------------------------------------------------
*/

it('finds a contact by its contact code with an exact filter', function () {
    Http::fake(['api.xero.com/*' => Http::response(['Contacts' => [['ContactID' => 'c-7']]])]);

    expect(XeroBridge::contacts()->findByNumber(' 202401012345 ')['ContactID'])->toBe('c-7');

    Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'ContactNumber=="202401012345"'));
});

it('asks Xero nothing for a blank contact code', function () {
    Http::fake();

    expect(XeroBridge::contacts()->findByNumber('  '))->toBeNull();

    Http::assertNothingSent();
});

it('takes the contact code as a firstOrCreate key', function () {
    Http::fake(['api.xero.com/*' => Http::sequence()
        ->push(['Contacts' => []])
        ->push(['Contacts' => [['ContactID' => 'c-new']]])]);

    $contact = XeroBridge::contacts()->firstOrCreate(['ContactNumber' => 'ACME-1'], ['Name' => 'Acme Sdn Bhd']);

    expect($contact['ContactID'])->toBe('c-new');
    Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && $r['Contacts'][0]['ContactNumber'] === 'ACME-1');
});

/*
|--------------------------------------------------------------------------
| History
|--------------------------------------------------------------------------
*/

it('adds a History note to a contact and to an invoice', function (string $resource, string $path) {
    Http::fake(['api.xero.com/*' => Http::response(['HistoryRecords' => [['Details' => 'Checked with MyInvois.']]])]);

    $record = XeroBridge::{$resource}()->addNote('id-1', '  Checked with MyInvois. ');

    expect($record['Details'])->toBe('Checked with MyInvois.');
    Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
        && str_ends_with($r->url(), $path)
        && $r['HistoryRecords'][0]['Details'] === 'Checked with MyInvois.');
})->with([
    'contact' => ['contacts', '/Contacts/id-1/History'],
    'invoice' => ['invoices', '/Invoices/id-1/History'],
    'credit note' => ['creditNotes', '/CreditNotes/id-1/History'],
]);

it('cuts a note longer than Xero allows instead of losing it', function () {
    Http::fake(['api.xero.com/*' => Http::response(['HistoryRecords' => [[]]])]);

    XeroBridge::contacts()->addNote('id-1', str_repeat('a', 3000));

    Http::assertSent(function (Request $r) {
        $details = $r['HistoryRecords'][0]['Details'];

        return mb_strlen($details) === Contacts::NOTE_LIMIT && str_ends_with($details, '…');
    });
});

it('refuses an empty note before asking Xero', function () {
    Http::fake();

    expect(fn () => XeroBridge::invoices()->addNote('id-1', '   '))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
});

it('reads a record\'s History', function () {
    Http::fake(['api.xero.com/*' => Http::response(['HistoryRecords' => [
        ['Changes' => 'Note', 'Details' => 'one'],
        ['Changes' => 'Created', 'Details' => 'two'],
    ]])]);

    expect(XeroBridge::invoices()->history('INV-0001'))->toHaveCount(2);
});

/*
|--------------------------------------------------------------------------
| Contact groups
|--------------------------------------------------------------------------
*/

it('looks a group up among active groups only', function () {
    Http::fake(['api.xero.com/*' => Http::response(['ContactGroups' => [['ContactGroupID' => 'g-1']]])]);

    XeroBridge::contactGroups()->findByName('Online buyers');

    // A group deleted in Xero must not be quietly filled again.
    Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'Name=="Online buyers" AND Status=="ACTIVE"'));
});

it('makes the group when none is active, and takes the winner of a race', function () {
    Http::fake(['api.xero.com/*' => Http::sequence()
        ->push(['ContactGroups' => []])
        ->push(apiRefusal(), 400)
        ->push(['ContactGroups' => [['ContactGroupID' => 'g-winner']]])]);

    expect(XeroBridge::contactGroups()->findOrCreate('Online buyers')['ContactGroupID'])->toBe('g-winner');
});

it('adds members in one call and skips blank ids', function () {
    Http::fake(['api.xero.com/*' => Http::response(['Contacts' => []])]);

    XeroBridge::contactGroups()->addContacts('g-1', ['c-1', ' ', 'c-2']);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
        && str_ends_with($r->url(), '/ContactGroups/g-1/Contacts')
        && $r['Contacts'] === [['ContactID' => 'c-1'], ['ContactID' => 'c-2']]);
});

it('removes one member with a DELETE', function () {
    Http::fake(['api.xero.com/*' => Http::response(null, 204)]);

    XeroBridge::contactGroups()->removeContact('g-1', 'c-1');

    Http::assertSent(fn (Request $r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/ContactGroups/g-1/Contacts/c-1'));
});

it('refuses a group name that would break the filter', function () {
    expect(fn () => XeroBridge::contactGroups()->findByName('say "hi"'))->toThrow(InvalidArgumentException::class);
});

/*
|--------------------------------------------------------------------------
| Credit notes
|--------------------------------------------------------------------------
*/

it('creates a sales credit note with an idempotency key', function () {
    Http::fake(['api.xero.com/*' => Http::response(['CreditNotes' => [['CreditNoteID' => 'cn-1', 'Status' => 'DRAFT']]])]);

    $note = XeroBridge::creditNotes()->create([
        'Contact' => ['ContactID' => 'c-1'],
        'Status' => 'DRAFT',
        'LineItems' => [['Description' => 'Refund', 'Quantity' => 1, 'UnitAmount' => 50]],
    ]);

    expect($note['CreditNoteID'])->toBe('cn-1');
    Http::assertSent(fn (Request $r) => $r->method() === 'POST'
        && $r['CreditNotes'][0]['Type'] === 'ACCRECCREDIT'
        && $r->hasHeader('Idempotency-Key'));
});

it('refuses a credit note with no contact or an unknown type', function (array $note) {
    Http::fake();

    expect(fn () => XeroBridge::creditNotes()->create($note))->toThrow(InvalidArgumentException::class);

    Http::assertNothingSent();
})->with([
    'no contact' => [['LineItems' => []]],
    'unknown type' => [['Type' => 'ACCREC', 'Contact' => ['ContactID' => 'c-1']]],
]);

it('allocates a credit note to an invoice', function () {
    Http::fake(['api.xero.com/*' => Http::response(['Allocations' => [['Amount' => 50.0]]])]);

    $allocation = XeroBridge::creditNotes()->allocate('cn-1', 'inv-1', '50.00', '2026-12-22');

    expect($allocation['Amount'])->toEqual(50);
    Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
        && str_ends_with($r->url(), '/CreditNotes/cn-1/Allocations')
        && $r['Allocations'][0] === ['Invoice' => ['InvoiceID' => 'inv-1'], 'Amount' => 50.0, 'Date' => '2026-12-22']);
});

it('refuses an allocation of nothing', function (mixed $amount) {
    expect(fn () => XeroBridge::creditNotes()->allocate('cn-1', 'inv-1', $amount))->toThrow(InvalidArgumentException::class);
})->with([0, -5, 'ten']);

it('voids and approves by status', function (string $method, string $status) {
    Http::fake(['api.xero.com/*' => Http::response(['CreditNotes' => [['Status' => $status]]])]);

    XeroBridge::creditNotes()->{$method}('CN-0001');

    Http::assertSent(fn (Request $r) => $r['CreditNotes'][0] === ['Status' => $status]);
})->with([
    ['authorise', 'AUTHORISED'],
    ['void', 'VOIDED'],
    ['delete', 'DELETED'],
]);

/*
|--------------------------------------------------------------------------
| Items
|--------------------------------------------------------------------------
*/

it('finds an item by code as a filter, so none is an empty answer', function () {
    Http::fake(['api.xero.com/*' => Http::response(['Items' => []])]);

    expect(XeroBridge::items()->findByCode('BAFT-PASS'))->toBeNull();

    Http::assertSent(fn (Request $r) => str_contains(urldecode($r->url()), 'Code=="BAFT-PASS"'));
});

it('creates a missing item with its code as the name by default', function () {
    Http::fake(['api.xero.com/*' => Http::sequence()
        ->push(['Items' => []])
        ->push(['Items' => [['ItemID' => 'i-1', 'Code' => 'BAFT-PASS']]])]);

    XeroBridge::items()->firstOrCreate('BAFT-PASS', ['Code' => 'IGNORED', 'IsSold' => true]);

    // The code asked for wins over one inside $item.
    Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
        && $r['Items'][0]['Code'] === 'BAFT-PASS'
        && $r['Items'][0]['Name'] === 'BAFT-PASS');
});

it('refuses an item code Xero would refuse', function (string $code) {
    expect(fn () => XeroBridge::items()->findByCode($code))->toThrow(InvalidArgumentException::class);
})->with(['', str_repeat('X', 31), 'A"B']);

/*
|--------------------------------------------------------------------------
| Tracking
|--------------------------------------------------------------------------
*/

it('lists tracking categories, archived ones only when asked', function () {
    Http::fake(['api.xero.com/*' => Http::response(['TrackingCategories' => [['Name' => 'Region']]])]);

    XeroBridge::settings()->trackingCategories();
    XeroBridge::settings()->trackingCategories(includeArchived: true);

    Http::assertSent(fn (Request $r) => ! str_contains($r->url(), 'includeArchived'));
    Http::assertSent(fn (Request $r) => str_contains($r->url(), 'includeArchived=true'));
});

it('sends every line back whole, so an edit keeps the tracking it does not mention', function () {
    $line = [
        'LineItemID' => 'li-1', 'Description' => 'Pass', 'Quantity' => 1.0, 'UnitAmount' => 100.0,
        'AccountCode' => '200', 'TaxType' => 'OUTPUT', 'LineAmount' => 100.0, 'TaxAmount' => 0.0,
        'Tracking' => [['Name' => 'Region', 'Option' => 'North']],
    ];

    Http::fake(['api.xero.com/*' => Http::sequence()
        ->push(['Invoices' => [['InvoiceID' => 'inv-1', 'LineItems' => [$line]]]])
        ->push(['Invoices' => [['InvoiceID' => 'inv-1']]])]);

    XeroBridge::invoices()->editLines('INV-0001', fn (array $l) => ['TaxType' => 'SR'] + $l);

    Http::assertSent(function (Request $r) {
        if ($r->method() !== 'POST') {
            return false;
        }

        $sent = $r['Invoices'][0]['LineItems'][0];

        return $sent['TaxType'] === 'SR'
            && $sent['Tracking'] === [['Name' => 'Region', 'Option' => 'North']]
            && ! array_key_exists('LineAmount', $sent)
            && str_ends_with($r->url(), '/Invoices/inv-1');
    });
});

/*
|--------------------------------------------------------------------------
| Masking
|--------------------------------------------------------------------------
*/

it('masks a personal number to its last four and shows a BRN whole', function () {
    expect(IdType::NRIC->display('770625-01-5324'))->toBe('••••5324')
        ->and(IdType::PASSPORT->display('A1234567'))->toBe('••••4567')
        ->and(IdType::BRN->display('202401012345'))->toBe('202401012345')
        ->and(IdType::mask('123'))->toBe('••••')
        ->and(IdType::mask('770625015324', 0))->toBe('••••')
        ->and(IdType::mask('770625015324', 99))->toBe('••••015324');
});

it('refuses a validation it cannot read as a race', function () {
    // A refusal for anything but the clash is the caller's to see.
    Http::fake(['api.xero.com/*' => Http::sequence()
        ->push(['Items' => []])
        ->push(apiRefusal('Account code is not valid'), 400)
        ->push(['Items' => []])]);

    expect(fn () => XeroBridge::items()->firstOrCreate('BAFT-PASS'))->toThrow(XeroValidationException::class);
});
