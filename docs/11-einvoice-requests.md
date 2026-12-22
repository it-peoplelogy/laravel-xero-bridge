# 11. E-invoice requests, before payment

Since 1.9.0. Optional: nothing here runs until your app calls it, and it needs
[MyInvois](08-myinvois-tin-validation.md) switched on to check a TIN.

A buyer who wants an e-invoice in their own name has to give their TIN and their registration or ID
number, and LHDN has to accept the pair. This module asks for that **before payment**, while the buyer
is still on your form and can correct a mistake, and takes care of what happens when LHDN cannot be
asked at that moment.

- [The flow](#the-flow)
- [Setting it up](#setting-it-up)
- [On the form: `choose()` and `decline()`](#on-the-form-choose-and-decline)
- [The buyer's contact: `syncContact()`](#the-buyers-contact-synccontact)
- [Once the sale is made: `saleMade()`](#once-the-sale-is-made-salemade)
- [When LHDN cannot be reached: the retry](#when-lhdn-cannot-be-reached-the-retry)
- [The window](#the-window)
- [After payment: the enquiry line and late requests](#after-payment-the-enquiry-line-and-late-requests)
- [Events and Finance emails](#events-and-finance-emails)
- [Classification codes](#classification-codes)
- [What is stored](#what-is-stored)
- [Every setting](#every-setting)

---

## The flow

```
booking form ──► "I want an e-invoice"? ── no ──► EInvoice::decline($order) ──► pay
                         │
                        yes
                         ▼
             EInvoice::choose($order, $buyer)   ── LHDN checks the TIN ──
                         │
       ┌─────────────────┼──────────────────────────┐
     valid          unavailable                   invalid
       │        (LHDN down, rate-limited)            │
       │                 │                     stay on the form:
       ▼                 ▼                     correct it, or untick
  syncContact()     syncContact()
  raise invoice     raise invoice AWAITING APPROVAL
  pay               pay
  saleMade()        saleMade(..., held: true)
                         │
             myinvois:retry-tin-checks, every 15 minutes
                         │
          ┌──────────────┼───────────────────────┐
        valid          invalid             window closed
   TIN onto contact,  stop, tell Finance   stop, tell Finance
   approve invoice    (EInvoiceTinRefused) (EInvoiceTinGaveUp)
 (EInvoiceTinVerified)
```

The pieces your app owns are the form, the payment and the invoice. The package owns the record of
the buyer's answer, the TIN check, the contact, the retry and the approval of a held invoice.

## Setting it up

1. Turn MyInvois on, as in [Turning it on](08-myinvois-tin-validation.md#turning-it-on).
2. Publish and run its migrations, which include the `einvoice_choices` table:

   ```bash
   php artisan vendor:publish --tag=myinvois-migrations
   php artisan migrate
   ```

3. Schedule the retry, at least as often as `EINVOICE_RETRY_EVERY_MINUTES` (15 by default):

   ```php
   Schedule::command('myinvois:retry-tin-checks')
       ->everyFifteenMinutes()
       ->withoutOverlapping()
       ->onOneServer();
   ```

4. Run `php artisan myinvois:status` to see every setting in use.

## On the form: `choose()` and `decline()`

```php
use Peoplelogy\XeroBridge\Contacts\BuyerAddress;
use Peoplelogy\XeroBridge\Contacts\BuyerDetails;
use Peoplelogy\XeroBridge\EInvoice\Facades\EInvoice;
use Peoplelogy\XeroBridge\EInvoice\Models\EInvoiceChoice;

if (! $request->boolean('wants_einvoice')) {
    EInvoice::decline($order);

    return $this->toPayment($order);
}

$buyer = new BuyerDetails(
    name: $request->input('company_name'),
    email: $request->input('email'),
    tin: $request->input('tin'),
    idType: 'BRN',                              // or NRIC, PASSPORT, ARMY
    idValue: $request->input('registration_number'),
    address: BuyerAddress::text($request->input('address')),
);

$choice = EInvoice::choose($order, $buyer, EInvoiceChoice::COMPANY);

if (! $choice->canPay()) {
    return back()->withErrors(['tin' => __("tin.{$choice->tin_reason}")]);
}
```

`choose()` needs the TIN, the ID type and the ID number, and throws `InvalidArgumentException` without
them: an e-invoice cannot be issued on less. It asks LHDN with
[`check()`](08-myinvois-tin-validation.md#check-the-answer-for-a-form) and records the answer on the
choice:

| `tin_status` | What it means | `canPay()` |
|---|---|---|
| `valid` | LHDN holds this TIN with this number | yes |
| `general` | one of LHDN's general TINs, with a number it takes | yes |
| `invalid` | LHDN refused the pair, or it cannot be one | no: the buyer corrects it or unticks the box |
| `unavailable` | LHDN could not be asked: down, slow or rate-limited | yes, unless `EINVOICE_PROCEED_WHEN_UNAVAILABLE=false` |

`tin_reason` is `check()`'s stable reason code (`not_matched`, `tin_format`, `rate_limited`…), for your
own wording beside the field.

There is **one choice per sale**. A buyer who corrects their TIN, or changes their mind, changes the
same row; `decline()` clears every detail a `choose()` stored. `EInvoice::for($order)` reads it back.

`$kind` is `EInvoiceChoice::INDIVIDUAL` (the default) or `EInvoiceChoice::COMPANY`. It is recorded for
your reports and for Finance; the package treats both alike.

## The buyer's contact: `syncContact()`

Once the buyer may pay, put them on their Xero contact and raise the invoice to that contact:

```php
$sync = EInvoice::syncContact($choice);

XeroBridge::invoices()->for($order)->create([
    'Type' => 'ACCREC',
    'Contact' => ['ContactID' => $sync->contactId()],
    'Status' => $choice->shouldHoldInvoice() ? 'SUBMITTED' : 'AUTHORISED',
    // ...
]);
```

`syncContact()` is [`contacts()->syncForBuyer()`](03-contacts-payments-settings.md#keeping-a-buyers-contact-up-to-date-syncforbuyer)
with the buyer the choice recorded, on the connection it was made for, and it remembers the contact on
the choice. The TIN and ID number count as confirmed only when LHDN said `valid`: a general TIN never
replaces a buyer's own on a contact that holds one. Anything the contact rules did not let it write is
in `$sync->differences`, and is emailed to Finance when `EINVOICE_FINANCE_EMAIL` is set.

Details changed before the sale is made can be a different buyer — the colleague who pays for the
team — so a `choose()` with new details forgets the contact found for the old ones, and the next
`syncContact()` searches again.

## Once the sale is made: `saleMade()`

```php
EInvoice::saleMade($order, $paidAt, $invoiceId, $sync->contactId(), held: $choice->shouldHoldInvoice());
```

Call it when the sale is paid, or invoiced if that comes first. It starts the buyer's window from that
moment and tells the retry which invoice and contact to finish. Called again — the invoice of a booking
paid after it was invoiced — it keeps the first moment and takes the newer ids.

`shouldHoldInvoice()` is true when the buyer wants an e-invoice, LHDN could not check their TIN, and
`EINVOICE_HOLD_UNVERIFIED` is on. Raise that invoice as **Awaiting Approval** (`SUBMITTED`), so an
e-invoicing app that sends every approved invoice does not send it with details LHDN may still refuse.

## When LHDN cannot be reached: the retry

`myinvois:retry-tin-checks` asks LHDN again about every TIN it could not check, each no sooner than
`EINVOICE_RETRY_EVERY_MINUTES` after the last try. Most runs find nothing due, which costs one query and
no call to LHDN. `--dry-run` lists what is due, and what would be given up, without asking anyone.

| LHDN's answer | What happens |
|---|---|
| valid | The checked TIN and ID number go onto the buyer's contact, then the held invoice is approved (`EINVOICE_APPROVE_WHEN_VERIFIED`). `EInvoiceTinVerified` fires. |
| invalid | The retry stops, Finance is emailed, `EInvoiceTinRefused` fires. The invoice stays held: what to do with it is the seller's call. |
| still unavailable | Tried again later. |
| the window has closed | The retry stops without asking, Finance is emailed, `EInvoiceTinGaveUp` fires. The invoice stays held. |

The contact goes first because the e-invoicing app reads the buyer from it when the approved invoice
reaches it. A contact that cannot be updated keeps its invoice held, and Finance is told.

Approval is the package's only write to an invoice. With `EINVOICE_APPROVE_WHEN_VERIFIED=false` it
leaves that to your listener on `EInvoiceTinVerified`.

## The window

How long a buyer has to ask for an e-invoice, counted from the sale:

| `EINVOICE_WINDOW` | Closes |
|---|---|
| `month_end` (default) | at 23:59:59 on the last day of the sale's calendar month |
| `hours` | `EINVOICE_WINDOW_HOURS` (24 by default) after the sale |
| `earlier` | at whichever of the two comes first |

The month is the month in `EINVOICE_TIMEZONE` (`Asia/Kuala_Lumpur` by default), so a sale at 23:30 UTC
on 30 November is a December sale. The retry stops when the window closes. Until `saleMade()` is
called, the window runs from the moment the buyer chose, so a buyer who never pays is not retried for
ever.

```php
$choice->window()?->closesAt;      // a CarbonImmutable in the window's timezone
$choice->window()?->isOpen();
EInvoiceWindow::from($saleAt)->closesAtIso();
```

## After payment: the enquiry line and late requests

**The enquiry line.** With `EINVOICE_ENQUIRY_EMAIL` set, `EInvoice::enquiryLine()` gives the sentence to
put on the payment return page — paid or not — and in receipts:

> If you have further enquiries about your payment, please contact accounts@example.com.

It is a translation, `xero-bridge::einvoice.enquiry`, in English, Malay (`ms`) and Simplified Chinese
(`zh_CN`), in the app's locale or the one you pass. Reword it by publishing the translations and editing
`lang/vendor/xero-bridge/{locale}/einvoice.php`:

```bash
php artisan vendor:publish --tag=xero-bridge-translations
```

With no address set it returns `null`: show nothing.

**Late requests.** `EINVOICE_REQUEST_AFTER_PAYMENT` is off by default: a buyer who said no before paying
is pointed at the enquiry address, and your app hides every after-payment "Request e-invoice" button,
link and line. Turned on, `EInvoice::acceptsLateRequest($order)` says whether this sale's window is still
open, and a late request is a `choose()` like any other.

## Events and Finance emails

| Event | When | Carries |
|---|---|---|
| `EInvoiceTinVerified` | a retried TIN passed | `$event->choice` |
| `EInvoiceTinRefused` | a retried TIN was refused | `$event->choice` |
| `EInvoiceTinGaveUp` | the window closed with LHDN still not answering | `$event->choice` |

With `EINVOICE_FINANCE_EMAIL` set (comma-separated), a short plain-text email also goes out when a retry
is refused or given up, when a passed TIN cannot be put on the contact, and when a contact holds details
the contact rules left alone. It names the sale, the Xero invoice and contact, the buyer's name and
kind, the ID type and the last four characters of the TIN — **never the ID number or the whole TIN**.
Differences in a TIN or ID number are shown masked; any other field is named only, to be compared in
Xero. The events fire whether or not an email goes.

## Classification codes

Every line of an e-invoice carries one of LHDN's classification codes. The package keeps the map, and
writes nothing to Xero from it: how the code reaches the e-invoice depends on the app that submits it.

```php
use Peoplelogy\XeroBridge\EInvoice\Classification;

EInvoice::classificationFor('WORKSHOP');                       // the item's code, or the default
Classification::fromConfig()->consolidated();                  // the monthly consolidated e-invoice
```

```bash
EINVOICE_CLASSIFICATION_DEFAULT=022                     # Others
EINVOICE_CLASSIFICATION_CONSOLIDATED=004                # Consolidated e-Invoice
EINVOICE_CLASSIFICATION_ITEMS=WORKSHOP=010,BOOK=022     # item code=code
```

Item codes are matched whatever their case. A code that is not three digits is not used: the default
stands in, and `myinvois:status` warns.

## What is stored

One row per sale in `einvoice_choices`:

- `details` — everything the buyer gave, the ID number included, **encrypted** with your `APP_KEY`
  (Laravel's `encrypted:array` cast) and hidden from `toArray()` and JSON;
- `id_type`, `tin_last4` and `buyer_kind`, for screens that must not decrypt;
- the TIN check: `tin_status`, `tin_reason`, `tin_checked_at`, `attempts`;
- the retry: `next_attempt_at`, `retry_until`, `retry_stopped_at`, `retry_outcome`;
- the sale: `sale_type`/`sale_id` (a morph to your record), `sale_at`, `xero_invoice_id`,
  `xero_contact_id`, `invoice_held`, `connection`.

`$choice->displayId()` gives the ID number as a screen may show it: a BRN whole, a personal number as
`••••5678`. Rotating `APP_KEY` without `APP_PREVIOUS_KEYS` makes `details` unreadable, as it does every
encrypted column.

`xero-bridge:prune` never touches this table: it is the record that a buyer was asked. How long to keep
it, and when to clear `details` from old rows, is the seller's retention policy to apply.

## Every setting

All in the `einvoice` block of `config/myinvois.php`. Each has a default, so none needs to be in `.env`;
a blank or mistyped value takes the default, and `myinvois:status` warns about it.

| Setting | Default | Takes |
|---|---|---|
| `EINVOICE_WINDOW` | `month_end` | `month_end`, `hours` or `earlier` |
| `EINVOICE_WINDOW_HOURS` | `24` | hours, 1 to 744 |
| `EINVOICE_TIMEZONE` | `Asia/Kuala_Lumpur` | a timezone name |
| `EINVOICE_REQUEST_AFTER_PAYMENT` | `false` | `true` or `false` |
| `EINVOICE_ENQUIRY_EMAIL` | none | one email address |
| `EINVOICE_PROCEED_WHEN_UNAVAILABLE` | `true` | `true` or `false` |
| `EINVOICE_HOLD_UNVERIFIED` | `true` | `true` or `false` |
| `EINVOICE_APPROVE_WHEN_VERIFIED` | `true` | `true` or `false` |
| `EINVOICE_RETRY_EVERY_MINUTES` | `15` | minutes, 5 to 1440 |
| `EINVOICE_FINANCE_EMAIL` | none | email addresses, comma-separated |
| `EINVOICE_CLASSIFICATION_DEFAULT` | `022` | a three-digit code |
| `EINVOICE_CLASSIFICATION_CONSOLIDATED` | `004` | a three-digit code |
| `EINVOICE_CLASSIFICATION_ITEMS` | none | `ITEM=code` pairs, comma-separated |
| `EINVOICE_TABLE` | `einvoice_choices` | a table name |

The contact rules `syncContact()` follows are Xero settings, in `config/xero-bridge.php`: see
[Keeping a buyer's contact up to date](03-contacts-payments-settings.md#keeping-a-buyers-contact-up-to-date-syncforbuyer).
