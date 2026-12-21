<?php

declare(strict_types=1);

use Peoplelogy\XeroBridge\Contacts\BuyerAddress;
use Peoplelogy\XeroBridge\Contacts\BuyerDetails;
use Peoplelogy\XeroBridge\Contacts\ContactSettings;
use Peoplelogy\XeroBridge\MyInvois\IdType;

/*
|--------------------------------------------------------------------------
| Where each buyer detail lands on a Xero contact
|--------------------------------------------------------------------------
|
| An e-invoicing app reads the buyer from the invoice's contact, so every
| application has to put the same detail in the same field. These pin the
| mapping.
*/

function buyerSettings(array $raw = []): ContactSettings
{
    return ContactSettings::fromConfig($raw);
}

it('puts a company\'s TIN and registration number where Xero keeps them', function () {
    $contact = (new BuyerDetails(
        name: 'Contoh Sdn. Bhd.',
        email: 'accounts@contoh.example',
        tin: 'c 1234-5678090',
        idType: IdType::BRN,
        idValue: '2020-0101-2345',
    ))->toContact(buyerSettings());

    expect($contact)->toBe([
        'EmailAddress' => 'accounts@contoh.example',
        'TaxNumber' => 'C12345678090',
        'CompanyNumber' => '202001012345',
    ]);
});

it('never includes the name, which createForBuyer decides and updateForBuyer never changes', function () {
    expect((new BuyerDetails(name: 'Contoh Sdn. Bhd.'))->toContact(buyerSettings()))->toBe([]);
});

it('puts an individual\'s NRIC in the registration number with its type in front', function () {
    $contact = (new BuyerDetails(
        name: 'Ahmad bin Ali',
        tin: 'IG12345678090',
        idType: 'nric',
        idValue: '900101-14-5678',
    ))->toContact(buyerSettings());

    // The prefix is what tells it apart from a 12-digit BRN.
    expect($contact['CompanyNumber'])->toBe('NRIC900101145678')
        ->and($contact['TaxNumber'])->toBe('IG12345678090');
});

it('keeps an individual\'s ID number out of Xero when told to', function () {
    $contact = (new BuyerDetails(
        name: 'Ahmad bin Ali',
        idType: IdType::PASSPORT,
        idValue: 'A1234567',
    ))->toContact(buyerSettings(['personal_id' => 'none']));

    expect($contact)->not->toHaveKey('CompanyNumber');
});

it('still writes a company\'s BRN when individuals\' numbers are kept out', function () {
    $contact = (new BuyerDetails(name: 'Contoh', idType: IdType::BRN, idValue: '202001012345'))
        ->toContact(buyerSettings(['personal_id' => 'none']));

    expect($contact['CompanyNumber'])->toBe('202001012345');
});

it('writes the SST number only where a setting points, and never over the buyer\'s other details', function () {
    $buyer = new BuyerDetails(name: 'Contoh', tin: 'C12345678090', sstNumber: 'W10-1808-32000001');

    expect($buyer->toContact(buyerSettings()))->not->toHaveKey('AccountNumber')
        ->and($buyer->toContact(buyerSettings(['sst_field' => 'AccountNumber']))['AccountNumber'])
        ->toBe('W10-1808-32000001')
        // A setting naming the TIN's field would overwrite the TIN: refused.
        ->and($buyer->toContact(buyerSettings(['sst_field' => 'TaxNumber']))['TaxNumber'])
        ->toBe('C12345678090');
});

it('sends the phone as the DEFAULT phone', function () {
    expect((new BuyerDetails(name: 'Contoh', phone: ' +60123456789 '))->toContact(buyerSettings())['Phones'])
        ->toBe([['PhoneType' => 'DEFAULT', 'PhoneNumber' => '+60123456789']]);
});

it('puts a one-box address into the lines exactly as typed, without guessing a postcode or state', function () {
    $contact = (new BuyerDetails(
        name: 'Contoh',
        address: BuyerAddress::text("12 Jalan Contoh\n\n  Taman Contoh  \r\n47301 Petaling Jaya\nSelangor\nMalaysia"),
    ))->toContact(buyerSettings());

    // Five lines of text: the fifth is kept on the fourth rather than lost.
    expect($contact['Addresses'])->toBe([[
        'AddressType' => 'POBOX',
        'AddressLine1' => '12 Jalan Contoh',
        'AddressLine2' => 'Taman Contoh',
        'AddressLine3' => '47301 Petaling Jaya',
        'AddressLine4' => 'Selangor, Malaysia',
    ]]);
});

it('puts a structured address into Xero\'s own fields', function () {
    $contact = (new BuyerDetails(
        name: 'Contoh',
        address: BuyerAddress::fields(
            line1: '12 Jalan Contoh',
            line2: '',
            city: 'Petaling Jaya',
            region: 'Selangor',
            postcode: '47301',
            country: 'Malaysia',
        ),
    ))->toContact(buyerSettings(['address_type' => 'street']));

    expect($contact['Addresses'])->toBe([[
        'AddressType' => 'STREET',
        'AddressLine1' => '12 Jalan Contoh',
        'City' => 'Petaling Jaya',
        'Region' => 'Selangor',
        'PostalCode' => '47301',
        'Country' => 'Malaysia',
    ]]);
});

it('writes no address at all for an empty one', function () {
    expect((new BuyerDetails(name: 'Contoh', address: BuyerAddress::text("  \n ")))->toContact(buyerSettings()))
        ->not->toHaveKey('Addresses');
});

it('lets extra fields through, but never over the buyer\'s own details', function () {
    $contact = (new BuyerDetails(
        name: 'Contoh',
        tin: 'C12345678090',
        extra: ['ContactNumber' => 'CUST-001', 'TaxNumber' => 'C99999999999'],
    ))->toContact(buyerSettings());

    expect($contact['ContactNumber'])->toBe('CUST-001')
        ->and($contact['TaxNumber'])->toBe('C12345678090');
});

it('tidies the name the way Xero insists', function () {
    expect((new BuyerDetails(name: "  Contoh   Sdn.\tBhd.  "))->name)->toBe('Contoh Sdn. Bhd.');
});

it('refuses a buyer with no name', function () {
    new BuyerDetails(name: '   ');
})->throws(InvalidArgumentException::class, 'needs a name');

/*
|--------------------------------------------------------------------------
| Settings: a default for every key, whatever the host wrote
|--------------------------------------------------------------------------
*/

it('uses the defaults when the host set nothing', function () {
    $settings = buyerSettings();

    expect($settings->nameClash())->toBe('email')
        ->and($settings->nameClashMax())->toBe(9)
        ->and($settings->personalId())->toBe('company_number')
        ->and($settings->sstField())->toBeNull()
        ->and($settings->addressType())->toBe('POBOX');
});

it('uses the defaults when the host left the values blank', function () {
    $settings = buyerSettings([
        'name_clash' => '', 'name_clash_max' => '', 'personal_id' => ' ', 'sst_field' => '', 'address_type' => '',
    ]);

    expect($settings->nameClash())->toBe('email')
        ->and($settings->nameClashMax())->toBe(9)
        ->and($settings->personalId())->toBe('company_number')
        ->and($settings->sstField())->toBeNull()
        ->and($settings->addressType())->toBe('POBOX');
});

it('uses the defaults for values it does not understand, and says so', function () {
    $settings = buyerSettings(['name_clash' => 'emial', 'name_clash_max' => 'lots', 'sst_field' => 'Name']);

    expect($settings->nameClash())->toBe('email')
        ->and($settings->nameClashMax())->toBe(9)
        ->and($settings->sstField())->toBeNull();

    $described = $settings->describe();

    expect($described['name_clash']['state'])->toBe('not_understood')
        ->and($described['name_clash_max']['state'])->toBe('not_understood')
        ->and($described['sst_field']['state'])->toBe('not_understood')
        ->and($described['personal_id']['state'])->toBe('default')
        ->and($described['name_clash']['env'])->toBe('XERO_CONTACT_NAME_CLASH');
});

it('keeps the clash limit between 2 and 50', function () {
    expect(buyerSettings(['name_clash_max' => '500'])->nameClashMax())->toBe(50)
        ->and(buyerSettings(['name_clash_max' => '1'])->nameClashMax())->toBe(2);
});

it('reads the config block when given none', function () {
    config()->set('xero-bridge.contacts.name_clash', 'number');

    expect(ContactSettings::fromConfig()->nameClash())->toBe('number')
        ->and(ContactSettings::fromConfig()->describe()['name_clash']['state'])->toBe('set');
});
