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

/*
|--------------------------------------------------------------------------
| syncForBuyer: the contact rules
|--------------------------------------------------------------------------
*/

/**
 * Xero holding these contacts: lookups are answered from them, a create
 * gives c-new, an update echoes the contact with the change, and contact
 * groups answer with g-1.
 *
 * @param  list<array<string, mixed>>  $contacts
 */
function xeroHolding(array $contacts, ?Closure $create = null): void
{
    Http::fake(['api.xero.com/*' => function (Request $r) use ($contacts, $create) {
        $url = urldecode($r->url());

        if (str_contains($url, 'ContactGroups')) {
            return Http::response(['ContactGroups' => [['ContactGroupID' => 'g-1', 'Name' => 'Online buyers']]]);
        }

        if ($r->method() === 'PUT') {
            return $create !== null ? $create($r) : Http::response(['Contacts' => [['ContactID' => 'c-new'] + $r->data()['Contacts'][0]]]);
        }

        if ($r->method() === 'POST') {
            $id = basename((string) parse_url($r->url(), PHP_URL_PATH));
            $held = collect($contacts)->firstWhere('ContactID', $id) ?? [];

            return Http::response(['Contacts' => [array_merge($held, $r->data()['Contacts'][0])]]);
        }

        if (preg_match('/where=(\w+)=="([^"]*)"/', $url, $m) === 1) {
            return Http::response(['Contacts' => array_values(array_filter(
                $contacts,
                fn (array $c) => strcasecmp((string) ($c[$m[1]] ?? ''), $m[2]) === 0,
            ))]);
        }

        $id = basename((string) parse_url($r->url(), PHP_URL_PATH));

        return Http::response(['Contacts' => array_values(array_filter($contacts, fn (array $c) => $c['ContactID'] === $id))]);
    }]);
}

/** The fields of the one update sent, or null when nothing was updated. */
function contactWritten(): ?array
{
    $post = Http::recorded()->first(fn (array $pair) => $pair[0]->method() === 'POST' && ! str_contains($pair[0]->url(), 'ContactGroups'));

    return $post === null ? null : $post[0]->data()['Contacts'][0];
}

function codeOf(BuyerDetails $buyer): string
{
    return (string) ContactSettings::fromConfig()->codeFor($buyer);
}

it('gives a person a code that is a keyed hash, and a company its BRN', function () {
    $person = codeOf(aBuyer());
    $company = codeOf(aBuyer(['idType' => IdType::BRN, 'idValue' => '2020 0101 2345']));

    expect($person)->toStartWith('ID-')
        ->and(strlen($person))->toBe(27)
        ->and($person)->not->toContain('900101')
        ->and($person)->toBe(codeOf(aBuyer(['idValue' => '900101-14-5678'])))
        ->and($company)->toBe('202001012345');

    config()->set('xero-bridge.contacts.code_key', 'another-key');
    expect(codeOf(aBuyer()))->not->toBe($person);

    config()->set('xero-bridge.contacts.code', 'none');
    expect(ContactSettings::fromConfig()->codeFor(aBuyer()))->toBeNull();
});

it('finds the buyer by their code first, and fills only what the contact has blank', function () {
    xeroHolding([[
        'ContactID' => 'c-1', 'ContactNumber' => codeOf(aBuyer()), 'Name' => 'Ahmad bin Ali',
        'EmailAddress' => '', 'TaxNumber' => 'IG99999999999',
    ]]);

    $sync = XeroBridge::contacts()->syncForBuyer(aBuyer());

    expect($sync->created)->toBeFalse()
        ->and($sync->foundBy)->toBe('code')
        ->and($sync->contactId())->toBe('c-1')
        ->and($sync->written)->toEqualCanonicalizing(['EmailAddress', 'CompanyNumber'])
        // An unchecked TIN never replaces the one on file. Both are masked:
        // an individual's TIN is personal data.
        ->and($sync->differences)->toBe(['TaxNumber' => ['••••9999', '••••8090']]);

    expect(contactWritten())->not->toHaveKey('TaxNumber')
        ->and(contactWritten())->not->toHaveKey('Name');
    Http::assertNotSent(fn (Request $r) => str_contains(urldecode($r->url()), 'EmailAddress=="'));
});

it('replaces the TIN and ID number when MyInvois has just confirmed them', function () {
    xeroHolding([[
        'ContactID' => 'c-1', 'ContactNumber' => codeOf(aBuyer()), 'EmailAddress' => 'ahmad@example.com',
        'TaxNumber' => 'IG99999999999', 'CompanyNumber' => 'NRIC900101145678',
    ]]);

    $sync = XeroBridge::contacts()->syncForBuyer(aBuyer(), verified: true);

    expect($sync->written)->toBe(['TaxNumber'])
        ->and($sync->hasDifferences())->toBeFalse()
        ->and(contactWritten())->toBe(['TaxNumber' => 'IG12345678090']);
});

it('reports a different email or phone without writing it, by default', function () {
    xeroHolding([[
        'ContactID' => 'c-1', 'ContactNumber' => codeOf(aBuyer()), 'EmailAddress' => 'old@example.com',
        'TaxNumber' => 'IG12345678090', 'CompanyNumber' => 'NRIC900101145678',
        // The same number written another way is not a difference.
        'Phones' => [['PhoneType' => 'DEFAULT', 'PhoneNumber' => '012-345 6789']],
    ]]);

    $sync = XeroBridge::contacts()->syncForBuyer(aBuyer(['phone' => '0123456789']), verified: true);

    expect($sync->written)->toBe([])
        ->and($sync->differences)->toBe(['EmailAddress' => ['old@example.com', 'ahmad@example.com']])
        ->and(contactWritten())->toBeNull();
});

it('writes the rest too when XERO_CONTACT_REPLACE_OTHERS is on', function () {
    config()->set('xero-bridge.contacts.replace_others', 'true');
    xeroHolding([['ContactID' => 'c-1', 'ContactNumber' => codeOf(aBuyer()), 'EmailAddress' => 'old@example.com']]);

    $sync = XeroBridge::contacts()->syncForBuyer(aBuyer());

    expect($sync->written)->toContain('EmailAddress')
        ->and(contactWritten()['EmailAddress'])->toBe('ahmad@example.com');
});

it('writes nothing to a found contact with filling switched off', function () {
    config()->set('xero-bridge.contacts.fill_blanks', 'false');
    xeroHolding([['ContactID' => 'c-1', 'ContactNumber' => codeOf(aBuyer())]]);

    expect(XeroBridge::contacts()->syncForBuyer(aBuyer())->written)->toBe([])
        ->and(contactWritten())->toBeNull();
});

it('passes over a contact with the buyer\'s email that carries someone else\'s code', function () {
    // A shared inbox: a colleague's contact has the email and their own code.
    xeroHolding([['ContactID' => 'c-colleague', 'ContactNumber' => 'ID-0000000000000000000000ff', 'EmailAddress' => 'ahmad@example.com']]);

    $sync = XeroBridge::contacts()->syncForBuyer(aBuyer());

    expect($sync->created)->toBeTrue()
        ->and($sync->contactId())->toBe('c-new');

    Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
        && $r->data()['Contacts'][0]['ContactNumber'] === codeOf(aBuyer()));
});

it('takes a contact found by email that has no code yet, and gives it the buyer\'s', function () {
    xeroHolding([['ContactID' => 'c-1', 'EmailAddress' => 'ahmad@example.com', 'Name' => 'Ahmad']]);

    $sync = XeroBridge::contacts()->syncForBuyer(aBuyer());

    expect($sync->foundBy)->toBe('email')
        ->and(contactWritten()['ContactNumber'])->toBe(codeOf(aBuyer()));
});

it('never changes a code already on a contact found by id', function () {
    xeroHolding([['ContactID' => 'c-1', 'ContactNumber' => 'FINANCE-7', 'EmailAddress' => 'ahmad@example.com']]);

    $sync = XeroBridge::contacts()->syncForBuyer(aBuyer(), contactId: 'c-1');

    expect($sync->foundBy)->toBe('id')
        ->and($sync->differences)->toHaveKey('ContactNumber')
        ->and(contactWritten() ?? [])->not->toHaveKey('ContactNumber');
});

it('matches by name only when configured to', function () {
    xeroHolding([['ContactID' => 'c-namesake', 'Name' => 'Ahmad bin Ali']]);

    expect(XeroBridge::contacts()->syncForBuyer(aBuyer(['email' => null]))->created)->toBeTrue();

    config()->set('xero-bridge.contacts.match', 'code,email,name');

    expect(XeroBridge::contacts()->syncForBuyer(aBuyer(['email' => null]))->foundBy)->toBe('name');
});

it('looks by email alone, and writes no code, with codes switched off', function () {
    config()->set('xero-bridge.contacts.code', 'none');
    xeroHolding([]);

    XeroBridge::contacts()->syncForBuyer(aBuyer());

    Http::assertNotSent(fn (Request $r) => str_contains(urldecode($r->url()), 'ContactNumber=="'));
    Http::assertSent(fn (Request $r) => $r->method() === 'PUT' && ! array_key_exists('ContactNumber', $r->data()['Contacts'][0]));
});

it('takes the contact another sync made between its search and its create', function () {
    $winner = ['ContactID' => 'c-winner', 'ContactNumber' => codeOf(aBuyer()), 'EmailAddress' => 'ahmad@example.com'];
    $searches = 0;

    Http::fake(['api.xero.com/*' => function (Request $r) use ($winner, &$searches) {
        if ($r->method() === 'PUT') {
            return Http::response(['Elements' => [['ValidationErrors' => [['Message' => 'The contact number is already assigned.']]]]], 400);
        }

        if ($r->method() === 'POST') {
            return Http::response(['Contacts' => [$winner]]);
        }

        // Nothing on the first two searches (code, email); the winner after.
        return Http::response(['Contacts' => $searches++ < 2 ? [] : [$winner]]);
    }]);

    $sync = XeroBridge::contacts()->syncForBuyer(aBuyer());

    expect($sync->created)->toBeFalse()
        ->and($sync->foundBy)->toBe('code')
        ->and($sync->contactId())->toBe('c-winner');
});

it('puts the contact in the configured group, made if Xero has none', function () {
    config()->set('xero-bridge.contacts.group', 'Online buyers');
    xeroHolding([]);

    XeroBridge::contacts()->syncForBuyer(aBuyer());

    Http::assertSent(fn (Request $r) => $r->method() === 'PUT'
        && str_ends_with($r->url(), '/ContactGroups/g-1/Contacts')
        && $r->data()['Contacts'] === [['ContactID' => 'c-new']]);
});

it('skips the group for a contact already in it, and joins none by default', function () {
    xeroHolding([['ContactID' => 'c-1', 'ContactNumber' => codeOf(aBuyer()),
        'ContactGroups' => [['ContactGroupID' => 'g-1', 'Name' => 'Online buyers']]]]);

    XeroBridge::contacts()->syncForBuyer(aBuyer());
    config()->set('xero-bridge.contacts.group', 'online BUYERS');
    XeroBridge::contacts()->syncForBuyer(aBuyer());

    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'ContactGroups'));
});

it('masks a personal ID number in a difference and keeps a BRN whole', function () {
    xeroHolding([
        ['ContactID' => 'c-1', 'CompanyNumber' => 'NRIC111111111111'],
        ['ContactID' => 'c-2', 'CompanyNumber' => '199901000001', 'TaxNumber' => 'C11111111111'],
    ]);

    $person = XeroBridge::contacts()->syncForBuyer(aBuyer(), contactId: 'c-1');
    $company = XeroBridge::contacts()->syncForBuyer(
        aBuyer(['tin' => 'C22222222222', 'idType' => IdType::BRN, 'idValue' => '202001012345']),
        contactId: 'c-2',
    );

    expect($person->differences['CompanyNumber'])->toBe(['••••1111', '••••5678'])
        ->and($company->differences['CompanyNumber'])->toBe(['199901000001', '202001012345'])
        ->and($company->differences['TaxNumber'])->toBe(['C11111111111', 'C22222222222']);
});
