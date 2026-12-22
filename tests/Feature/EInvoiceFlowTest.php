<?php

declare(strict_types=1);

use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Peoplelogy\XeroBridge\Contacts\BuyerAddress;
use Peoplelogy\XeroBridge\Contacts\BuyerDetails;
use Peoplelogy\XeroBridge\EInvoice\EInvoiceSettings;
use Peoplelogy\XeroBridge\EInvoice\EInvoiceWindow;
use Peoplelogy\XeroBridge\EInvoice\Facades\EInvoice;
use Peoplelogy\XeroBridge\EInvoice\Models\EInvoiceChoice;
use Peoplelogy\XeroBridge\Events\EInvoiceTinGaveUp;
use Peoplelogy\XeroBridge\Events\EInvoiceTinRefused;
use Peoplelogy\XeroBridge\Events\EInvoiceTinVerified;
use Peoplelogy\XeroBridge\MyInvois\TinCheck;
use Peoplelogy\XeroBridge\Support\Clock;

/*
| A sale's e-invoice from the buyer's answer before payment to the retry of a
| TIN LHDN could not check at the time.
*/

/** A stand-in for the app's own sale record. */
class FlowOrder extends Model
{
    protected $table = 'flow_orders';

    protected $guarded = [];

    public $timestamps = false;
}

beforeEach(function () {
    config()->set('myinvois.enabled', true);
    config()->set('myinvois.environment', 'sandbox');
    config()->set('myinvois.client_id', 'test-myinvois-client-id');
    config()->set('myinvois.client_secret', 'test-myinvois-client-secret');

    Schema::create('flow_orders', fn ($table) => $table->id());

    // 10 Dec 2026, 10:00 in Kuala Lumpur.
    Carbon::setTestNow(CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Kuala_Lumpur'));

    // Frozen in Kuala Lumpur time, not the app's UTC, so a moment stored
    // without converting it is eight hours out and the tests below see it.
    // Read it back with Clock::now(), never CarbonImmutable::now(): on
    // Carbon 2 that one ignores Carbon::setTestNow() and gives real time.

    // After the clock is set, so its token is fresh on the test's own clock.
    connection();
});

afterEach(fn () => Carbon::setTestNow());

/**
 * LHDN answers each validate call with the next status in turn. Xero holds
 * one contact, c-1, with an older TIN, and an invoice held as Awaiting
 * Approval until it is approved.
 */
function flowLhdn(int ...$statuses): void
{
    $validate = Http::sequence();

    foreach ($statuses as $status) {
        $validate->push([], $status);
    }

    Http::fake([
        'https://preprod-api.myinvois.hasil.gov.my/connect/token' => Http::response([
            'access_token' => 'lhdn-access-token', 'token_type' => 'Bearer', 'expires_in' => 3600,
        ]),
        'https://preprod-api.myinvois.hasil.gov.my/api/v1.0/taxpayer/validate/*' => $validate,
        // With flow.xero_down set, Xero refuses every write.
        'api.xero.com/*' => fn (Request $r) => config('flow.xero_down') && $r->method() !== 'GET'
            ? Http::response(['Message' => 'Xero is down for maintenance'], 503)
            : (str_contains($r->url(), '/Contacts')
            ? Http::response(['Contacts' => [array_merge(
                ['ContactID' => 'c-1', 'Name' => 'Aminah binti Ali', 'EmailAddress' => 'aminah@example.com', 'TaxNumber' => 'IG99999999999'],
                $r->method() === 'GET' ? [] : ($r->data()['Contacts'][0] ?? []),
            )]])
            : Http::response(['Invoices' => [[
                'InvoiceID' => 'inv-1', 'Status' => $r->method() === 'GET' ? 'SUBMITTED' : 'AUTHORISED',
            ]]])),
    ]);
}

function flowBuyer(): BuyerDetails
{
    return new BuyerDetails(
        name: 'Aminah binti Ali',
        email: 'aminah@example.com',
        tin: 'IG12345678090',
        idType: 'NRIC',
        idValue: '900101-14-5678',
        address: BuyerAddress::fields('1 Jalan Ampang', city: 'Kuala Lumpur', postcode: '50450', country: 'MY'),
    );
}

/** The plain-text body of every email sent, through the array mailer. */
function financeMails(): array
{
    return app('mail.manager')->mailer('array')->getSymfonyTransport()->messages()
        ->map(fn ($sent) => $sent->getOriginalMessage()->getTextBody())
        ->all();
}

function flowOrder(): FlowOrder
{
    return FlowOrder::create();
}

/*
|--------------------------------------------------------------------------
| The answer before payment
|--------------------------------------------------------------------------
*/

it('records a yes with the details encrypted and lets a buyer with a valid TIN pay', function () {
    flowLhdn(200);
    $order = flowOrder();

    $choice = EInvoice::choose($order, flowBuyer());

    expect($choice->wants_einvoice)->toBeTrue()
        ->and($choice->tin_status)->toBe(TinCheck::VALID)
        ->and($choice->canPay())->toBeTrue()
        ->and($choice->shouldHoldInvoice())->toBeFalse()
        ->and($choice->tin_last4)->toBe('8090')
        ->and($choice->displayId())->toBe('••••5678')
        ->and($choice->buyer()->idValue)->toBe('900101-14-5678');

    // Stored as the same instant, whatever zone the clock was frozen in.
    expect($choice->refresh()->decided_at->equalTo(Clock::now()))->toBeTrue()
        ->and($choice->tin_checked_at->equalTo(Clock::now()))->toBeTrue();

    // Encrypted at rest: the ID number is nowhere in the stored row.
    $raw = (string) DB::table('einvoice_choices')->value('details');
    expect($raw)->not->toContain('900101')->and($raw)->not->toContain('Aminah');

    // And never in the model's array form.
    expect($choice->toArray())->not->toHaveKey('details');
});

it('keeps a buyer whose TIN LHDN refused on the form', function () {
    flowLhdn(404);

    $choice = EInvoice::choose(flowOrder(), flowBuyer());

    expect($choice->tin_status)->toBe(TinCheck::INVALID)
        ->and($choice->canPay())->toBeFalse()
        ->and($choice->next_attempt_at)->toBeNull();
});

it('lets the buyer pay when LHDN cannot be reached, and holds the invoice for the retry', function () {
    flowLhdn(503);

    $choice = EInvoice::choose(flowOrder(), flowBuyer());

    expect($choice->tin_status)->toBe(TinCheck::UNAVAILABLE)
        ->and($choice->canPay())->toBeTrue()
        ->and($choice->shouldHoldInvoice())->toBeTrue()
        ->and($choice->next_attempt_at->equalTo(Clock::now()->addMinutes(15)))->toBeTrue()
        // Until the sale is made, the window runs from now.
        ->and($choice->retry_until->toDateString())->toBe('2026-12-31');
});

it('keeps the buyer on the form when LHDN is down and the app says so', function () {
    config()->set('myinvois.einvoice.proceed_when_unavailable', 'false');
    flowLhdn(503);

    expect(EInvoice::choose(flowOrder(), flowBuyer())->canPay())->toBeFalse();
});

it('records a no, with nothing about the buyer', function () {
    Http::fake();
    $order = flowOrder();

    $choice = EInvoice::decline($order);

    expect($choice->wants_einvoice)->toBeFalse()
        ->and($choice->details)->toBeNull()
        ->and($choice->canPay())->toBeTrue()
        ->and($choice->shouldHoldInvoice())->toBeFalse();

    Http::assertNothingSent();
});

it('keeps one row per sale when the buyer changes their answer', function () {
    flowLhdn(200);
    $order = flowOrder();

    EInvoice::choose($order, flowBuyer());
    EInvoice::decline($order);

    expect(EInvoiceChoice::query()->count())->toBe(1)
        ->and(EInvoice::for($order)->wants_einvoice)->toBeFalse();
});

it('refuses a yes without the TIN and ID LHDN needs', function () {
    expect(fn () => EInvoice::choose(flowOrder(), new BuyerDetails('Aminah', tin: 'IG12345678090')))
        ->toThrow(InvalidArgumentException::class);
});

/*
|--------------------------------------------------------------------------
| The window
|--------------------------------------------------------------------------
*/

it('closes at the end of the sale\'s calendar month, Malaysian time, by default', function () {
    $window = EInvoiceWindow::from(CarbonImmutable::parse('2026-12-31 23:30', 'Asia/Kuala_Lumpur'));

    expect($window->closesAtIso())->toBe('2026-12-31T23:59:59+08:00')
        ->and($window->isOpen(CarbonImmutable::parse('2027-01-01 00:00:01', 'Asia/Kuala_Lumpur')))->toBeFalse();

    // 23:30 UTC on 30 Nov is already 1 Dec in Kuala Lumpur: December's window.
    expect(EInvoiceWindow::from(CarbonImmutable::parse('2026-11-30 23:30', 'UTC'))->closesAt->toDateString())
        ->toBe('2026-12-31');
});

it('closes after so many hours, or whichever comes first, when set', function () {
    $sale = CarbonImmutable::parse('2026-12-31 20:00', 'Asia/Kuala_Lumpur');

    $hours = EInvoiceWindow::from($sale, EInvoiceSettings::fromConfig(['window' => 'hours', 'window_hours' => '24']));
    $earlier = EInvoiceWindow::from($sale, EInvoiceSettings::fromConfig(['window' => 'earlier', 'window_hours' => '24']));

    expect($hours->closesAtIso())->toBe('2027-01-01T20:00:00+08:00')
        ->and($earlier->closesAtIso())->toBe('2026-12-31T23:59:59+08:00');
});

it('takes a late request only with the switch on and the window open', function () {
    Http::fake();
    $order = flowOrder();
    EInvoice::decline($order);
    EInvoice::saleMade($order, Clock::now());

    expect(EInvoice::acceptsLateRequest($order))->toBeFalse();

    config()->set('myinvois.einvoice.request_after_payment', 'true');

    expect(EInvoice::acceptsLateRequest($order))->toBeTrue()
        ->and(EInvoice::acceptsLateRequest($order, CarbonImmutable::parse('2027-01-01 00:00:01', 'Asia/Kuala_Lumpur')))->toBeFalse();
});

it('gives the enquiry line only when an address is set, in the app\'s language', function () {
    expect(EInvoice::enquiryLine())->toBeNull();

    config()->set('myinvois.einvoice.enquiry_email', 'accounts@example.com');

    expect(EInvoice::enquiryLine())->toContain('accounts@example.com')
        ->and(EInvoice::enquiryLine('ms'))->toStartWith('Jika anda');
});

/*
|--------------------------------------------------------------------------
| The retry
|--------------------------------------------------------------------------
*/

it('approves the held invoice once LHDN accepts the TIN', function () {
    Event::fake([EInvoiceTinVerified::class]);
    flowLhdn(503, 200);
    $order = flowOrder();

    $choice = EInvoice::choose($order, flowBuyer());
    EInvoice::saleMade($order, Clock::now(), 'inv-1', 'c-1', held: $choice->shouldHoldInvoice());

    Carbon::setTestNow(Clock::now()->addMinutes(16));
    $this->artisan('myinvois:retry-tin-checks')->assertSuccessful();

    $choice->refresh();
    expect($choice->retry_outcome)->toBe(EInvoiceChoice::VERIFIED)
        ->and($choice->tin_status)->toBe(TinCheck::VALID)
        ->and($choice->invoice_held)->toBeFalse()
        ->and($choice->attempts)->toBe(2);

    // The checked TIN goes on the contact first, because the e-invoicing app
    // reads the buyer from it once the invoice is approved.
    $writes = Http::recorded()
        ->filter(fn (array $pair) => str_contains($pair[0]->url(), 'api.xero.com') && $pair[0]->method() === 'POST')
        ->map(fn (array $pair) => $pair[0]->data())
        ->values();

    expect($writes)->toHaveCount(2)
        ->and($writes[0]['Contacts'][0]['TaxNumber'])->toBe('IG12345678090')
        ->and($writes[1]['Invoices'][0]['Status'])->toBe('AUTHORISED');
    Event::assertDispatched(EInvoiceTinVerified::class);
});

it('leaves the invoice held and tells Finance when the contact cannot be updated', function () {
    config()->set('mail.default', 'array');
    config()->set('myinvois.einvoice.finance_email', 'finance@example.com');
    flowLhdn(503, 200);
    $order = flowOrder();

    $choice = EInvoice::choose($order, flowBuyer());
    EInvoice::saleMade($order, Clock::now(), 'inv-1', 'c-1', held: true);

    // Xero now refuses every write: the contact cannot take the checked TIN.
    config()->set('flow.xero_down', true);

    Carbon::setTestNow(Clock::now()->addMinutes(16));
    $this->artisan('myinvois:retry-tin-checks')->assertSuccessful();

    expect($choice->refresh()->retry_outcome)->toBe(EInvoiceChoice::VERIFIED)
        ->and($choice->invoice_held)->toBeTrue()
        ->and(financeMails())->toHaveCount(1)
        ->and(financeMails()[0])->toContain('could not be updated');
    Http::assertNotSent(fn (Request $r) => str_contains($r->url(), 'Invoices') && $r->method() === 'POST');
});

/*
|--------------------------------------------------------------------------
| The buyer's contact
|--------------------------------------------------------------------------
*/

it('puts the buyer on their contact before payment and remembers which it is', function () {
    flowLhdn(200);
    $order = flowOrder();
    $choice = EInvoice::choose($order, flowBuyer());

    $sync = EInvoice::syncContact($choice);

    expect($sync->contactId())->not->toBe('')
        ->and($choice->refresh()->xero_contact_id)->toBe($sync->contactId());
});

it('never treats an unchecked TIN as verified, and tells Finance what differs', function () {
    config()->set('mail.default', 'array');
    config()->set('myinvois.einvoice.finance_email', 'finance@example.com');
    flowLhdn(503);
    $order = flowOrder();
    $choice = EInvoice::choose($order, flowBuyer());
    EInvoice::saleMade($order, Clock::now(), xeroContactId: 'c-1');

    $sync = EInvoice::syncContact($choice->refresh());

    expect($sync->written)->not->toContain('TaxNumber')
        ->and($sync->differences)->toHaveKey('TaxNumber')
        ->and(financeMails())->toHaveCount(1);

    // Masked in the email: an individual's TIN is personal data.
    expect(financeMails()[0])->toContain('TaxNumber: on file ••••9999, given ••••8090')
        ->and(financeMails()[0])->not->toContain('IG12345678090')
        ->and(financeMails()[0])->not->toContain('900101');
});

it('refuses to sync a contact for a buyer who wanted no e-invoice', function () {
    Http::fake();
    $choice = EInvoice::decline(flowOrder());

    expect(fn () => EInvoice::syncContact($choice))->toThrow(InvalidArgumentException::class);
    Http::assertNothingSent();
});

it('searches for the contact again when the buyer changes their details before paying', function () {
    flowLhdn(200, 200);
    $order = flowOrder();
    EInvoice::choose($order, flowBuyer());
    EInvoice::for($order)->forceFill(['xero_contact_id' => 'c-old'])->save();

    EInvoice::choose($order, flowBuyer()->with(['DefaultCurrency' => 'MYR']));

    expect(EInvoice::for($order)->xero_contact_id)->toBeNull();
});

it('asks nothing before the next try is due', function () {
    flowLhdn(503, 200);
    EInvoice::choose(flowOrder(), flowBuyer());

    Carbon::setTestNow(Clock::now()->addMinutes(5));
    $this->artisan('myinvois:retry-tin-checks')->expectsOutputToContain('No TIN check is waiting')->assertSuccessful();
});

it('stops and tells Finance when LHDN refuses on a retry', function () {
    Event::fake([EInvoiceTinRefused::class]);
    config()->set('mail.default', 'array');
    config()->set('myinvois.einvoice.finance_email', 'finance@example.com, not-an-email');
    flowLhdn(503, 404);
    $order = flowOrder();

    EInvoice::choose($order, flowBuyer());
    Carbon::setTestNow(Clock::now()->addMinutes(16));
    $this->artisan('myinvois:retry-tin-checks')->assertSuccessful();

    expect(EInvoice::for($order)->retry_outcome)->toBe(EInvoiceChoice::REFUSED);
    Event::assertDispatched(EInvoiceTinRefused::class);

    $sent = app('mail.manager')->mailer('array')->getSymfonyTransport()->messages();
    expect($sent)->toHaveCount(1)
        ->and(array_map(fn ($a) => $a->getAddress(), $sent->first()->getOriginalMessage()->getTo()))->toBe(['finance@example.com'])
        ->and(financeMails()[0])->toContain('refused by LHDN')
        ->and(financeMails()[0])->toContain('TIN ending 8090')
        ->and(financeMails()[0])->not->toContain('900101');
});

it('gives up at the end of the window without asking LHDN again', function () {
    Event::fake([EInvoiceTinGaveUp::class]);
    flowLhdn(503);
    $order = flowOrder();

    EInvoice::choose($order, flowBuyer());
    EInvoice::saleMade($order, Clock::now(), 'inv-1', held: true);

    Carbon::setTestNow(CarbonImmutable::parse('2027-01-01 00:10', 'Asia/Kuala_Lumpur'));
    $this->artisan('myinvois:retry-tin-checks')->assertSuccessful();

    $choice = EInvoice::for($order);
    expect($choice->retry_outcome)->toBe(EInvoiceChoice::GAVE_UP)
        // Still held: what to do with it is the seller's call.
        ->and($choice->invoice_held)->toBeTrue()
        ->and($choice->attempts)->toBe(1);
    Event::assertDispatched(EInvoiceTinGaveUp::class);
});

it('lists what is due on a dry run and changes nothing', function () {
    flowLhdn(503);
    $order = flowOrder();
    EInvoice::choose($order, flowBuyer());

    Carbon::setTestNow(Clock::now()->addMinutes(16));
    $this->artisan('myinvois:retry-tin-checks --dry-run')->expectsOutputToContain('1 waiting')->assertSuccessful();

    expect(EInvoice::for($order)->attempts)->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Settings
|--------------------------------------------------------------------------
*/

it('stores every moment in the app\'s timezone, so it reads back as the same instant', function () {
    $kl = CarbonImmutable::parse('2026-12-10 10:00', 'Asia/Kuala_Lumpur');

    expect(EInvoiceChoice::moment($kl)->format('Y-m-d H:i e'))->toBe('2026-12-10 02:00 UTC')
        ->and(EInvoiceChoice::moment($kl)->equalTo($kl))->toBeTrue();

    config()->set('app.timezone', 'Asia/Kuala_Lumpur');
    expect(EInvoiceChoice::moment(CarbonImmutable::parse('2026-12-10 02:00', 'UTC'))->format('H:i'))->toBe('10:00');
});

it('falls back to every default on missing or mistyped settings', function () {
    $settings = EInvoiceSettings::fromConfig([
        'window' => 'fortnight',
        'window_hours' => 'lots',
        'timezone' => 'Mars/Olympus',
        'retry_every_minutes' => '1',
        'enquiry_email' => 'not an email',
    ]);

    expect($settings->window())->toBe('month_end')
        ->and($settings->windowHours())->toBe(24)
        ->and($settings->timezone())->toBe('Asia/Kuala_Lumpur')
        ->and($settings->retryEveryMinutes())->toBe(5)
        ->and($settings->enquiryEmail())->toBeNull()
        ->and($settings->describe()['window']['state'])->toBe('not_understood')
        ->and($settings->describe()['enquiry_email']['value'])->toBe('not set');
});
