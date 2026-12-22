<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Enabled
    |--------------------------------------------------------------------------
    |
    | OFF by default, and that default is load-bearing. This module talks to the
    | Malaysian Inland Revenue Board (LHDN / HASiL) and is of no use to anybody
    | outside Malaysia, so upgrading this package must never add a route, a
    | startup cost, or a nag about settings most consumers will never fill in.
    |
    | Nothing here touches the network until this is true. Calling the client
    | while it is false throws immediately, naming this key -- a far better
    | failure than a 401 six weeks later that nobody can place.
    |
    */

    'enabled' => (bool) env('MYINVOIS_ENABLED', false),

    /*
    |--------------------------------------------------------------------------
    | Environment
    |--------------------------------------------------------------------------
    |
    | 'sandbox' or 'production'. The identity service lives on the SAME host as
    | the API in each environment, so this one switch moves the token call and
    | the validate call together and they can never disagree.
    |
    | Sandbox and production issue SEPARATE Client IDs. An ID that works in one
    | is rejected by the other, so changing this without also changing the two
    | credentials below is a misconfiguration, not a promotion.
    |
    */

    'environment' => env('MYINVOIS_ENVIRONMENT', 'sandbox'),

    'base_urls' => [
        'production' => env('MYINVOIS_PRODUCTION_URL', 'https://api.myinvois.hasil.gov.my'),
        'sandbox' => env('MYINVOIS_SANDBOX_URL', 'https://preprod-api.myinvois.hasil.gov.my'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Credentials
    |--------------------------------------------------------------------------
    |
    | Issued per environment in the MyInvois portal under the taxpayer's ERP
    | registration. Deliberately NO defaults: a wrong-but-present value turns a
    | misconfiguration into an opaque 401 hours later, while a missing one
    | throws at the point of use with a message naming the key.
    |
    | This matters more here than it does for Xero. LHDN AUTO-BLOCKS a Client ID
    | that sends placeholder or blank values to the token endpoint -- their own
    | integration guidance names "0" and "YOUR_CLIENT_ID" -- so a copy-pasted
    | example does not merely fail, it can cost you the ID. The client therefore
    | refuses to send an obvious placeholder at all, and says so locally before
    | a single byte leaves the process.
    |
    | Matching is EXACT (trimmed, case-insensitive), never a substring test: a
    | legitimate high-entropy secret can easily contain "0" or "xxx", and
    | locking someone out of a working integration is worse than the guard.
    |
    */

    'client_id' => env('MYINVOIS_CLIENT_ID'),

    'client_secret' => env('MYINVOIS_CLIENT_SECRET'),

    /*
    | INTERMEDIARIES ONLY. A tax agent acting for another taxpayer sends that
    | taxpayer's identity in the `onbehalfof` header, as a TIN or as TIN:BRN
    | colon-separated. Leave null if you act for yourself, which is almost
    | everybody -- sending it when you are not a registered intermediary is
    | rejected.
    */

    'on_behalf_of' => env('MYINVOIS_ON_BEHALF_OF'),

    /*
    |--------------------------------------------------------------------------
    | Access token
    |--------------------------------------------------------------------------
    |
    | CACHING IS MANDATORY, not an optimisation. The token endpoint allows 12
    | requests per minute per Client ID, and LHDN names "acquiring a new
    | authentication token with every API call" as an anti-pattern in its own
    | integration guidance. A loop validating 50 taxpayers without a cached
    | token is blocked before it reaches the tenth.
    |
    | There is no refresh token: the client_credentials grant is simply re-run.
    | Because nothing ROTATES, two processes acquiring a token at the same
    | moment both get a valid one -- so unlike the Xero side, no cache lock is
    | needed and none is taken. That deletes the entire class of problem that
    | TokenManager exists to solve.
    |
    | `leeway` is subtracted from the token's own expires_in (3600) before it is
    | cached, so a token cannot expire in flight between this process reading it
    | and LHDN checking it.
    |
    */

    'token' => [
        'store' => env('MYINVOIS_TOKEN_CACHE_STORE'),   // null => the default cache store

        'leeway' => (int) env('MYINVOIS_TOKEN_LEEWAY', 60),
    ],

    /*
    |--------------------------------------------------------------------------
    | Validation result cache
    |--------------------------------------------------------------------------
    |
    | OFF by default (0 seconds). LHDN publishes no TTL for a validation RESULT
    | while also pushing ERP-side caching, so the revalidation policy is yours
    | and therefore has to be chosen deliberately.
    |
    | Why off by default: a cached "yes" is a compliance hazard in a way a
    | cached "no" is not. A counterparty can be deregistered between your cache
    | write and your invoice. The two TTLs are asymmetric on purpose -- a "yes"
    | is a durable fact about the world, a "no" is usually a typo the user is
    | about to correct, so it should expire fast or not be cached at all.
    |
    | Turn them on for a bulk reconciliation: the endpoint allows 60 requests
    | per minute per Client ID, which a nightly sweep over a customer table will
    | exhaust immediately.
    |
    | Note that cache keys hash the TIN and the ID value. They are personal
    | data and must not sit in plaintext in Redis, a MONITOR stream or a slow
    | log.
    |
    */

    'results' => [
        'matched_ttl' => (int) env('MYINVOIS_RESULT_MATCHED_TTL', 0),      // seconds; 0 => never cache a "yes"

        'unmatched_ttl' => (int) env('MYINVOIS_RESULT_UNMATCHED_TTL', 0),  // seconds; 0 => never cache a "no"

        'store' => env('MYINVOIS_RESULT_CACHE_STORE'),                     // null => the default cache store
    ],

    /*
    |--------------------------------------------------------------------------
    | Verdict record
    |--------------------------------------------------------------------------
    |
    | A durable record of what LHDN said about a buyer, and when.
    |
    | LHDN's own guidance is to validate "when the buyer entity is being defined
    | in your ERP system" and then reflect the result there rather than calling
    | again -- they treat repeated calls as malicious against a 60-per-minute
    | budget. A cache evaporates; this does not.
    |
    | WHAT IT STORES, AND WHAT IT DELIBERATELY DOES NOT. The TIN and the
    | identifier are NOT stored. They appear only as a keyed HMAC, because a
    | plain hash of a twelve-digit registration number is exhausted on a laptop
    | in under a second -- hashing alone would be theatre. Readable columns are
    | the id TYPE, the last four characters of the TIN, the verdict, the status,
    | LHDN's correlation id, the environment and the rules version.
    |
    | THE COST, SAID PLAINLY: the HMAC key is derived from your application key.
    | Rotate that and every stored hash becomes unmatchable -- old rows orphan,
    | and the next check writes a new one. That is the price of the identifier
    | being genuinely unrecoverable from this table.
    |
    | OFF by default, and it needs its table published and migrated.
    |
    */

    'audit' => [
        'enabled' => (bool) env('MYINVOIS_AUDIT', false),

        'table' => env('MYINVOIS_AUDIT_TABLE', 'myinvois_validations'),

        /*
        | Days a verdict is kept after it was last checked.
        |
        | Data minimisation, not volume control -- one row per subject means the
        | table cannot run away. The default is a little over a year, so an
        | annual review still finds last year's answer.
        |
        | Note this is NOT a statutory retention period. Malaysian tax law
        | requires seven years of sufficient records, but the artefact that
        | satisfies it is the validated e-Invoice itself, which already carries
        | the buyer's TIN. Nothing requires you to evidence the validation CALL.
        */
        'retain_days' => (int) env('MYINVOIS_AUDIT_RETAIN_DAYS', 400),
    ],

    /*
    |--------------------------------------------------------------------------
    | Check history
    |--------------------------------------------------------------------------
    |
    | One row per validation ATTEMPT, never updated: what was checked, by whom,
    | when, and what came back -- a match, a no-match, or the failure that kept
    | LHDN from answering (credentials refused, a rate limit, an outage, a
    | setting left blank). The verdict record above keeps only the LATEST answer
    | per TIN/ID pair; this keeps every one.
    |
    | WHAT A ROW KEEPS OF THE NUMBERS is fixed by the id type, not a setting:
    | a BRN check keeps the full TIN and BRN -- a company's public SSM
    | registration -- while an NRIC, PASSPORT or ARMY check keeps neither the
    | TIN nor the ID number, not even the last four characters, because both
    | identify a person and are personal data under the PDPA. That row is still
    | written, with its outcome, user and time.
    |
    | Every row carries the verdict record's keyed subject hash, so "every check
    | of this pair" and erasure work without the numbers, plus the signed-in
    | user who ran the check and the record named with MyInvois::for($model).
    |
    | OFF by default, and it needs its table published and migrated
    | (--tag=myinvois-migrations).
    |
    */

    'history' => [
        'enabled' => (bool) env('MYINVOIS_HISTORY', false),

        'table' => env('MYINVOIS_HISTORY_TABLE', 'myinvois_validation_history'),

        /*
        | Days a row is kept, counted from the check itself. Enforced by
        | xero-bridge:prune. History is a record of calls, not a statutory one:
        | the validated e-Invoice is what tax law asks you to keep.
        */
        'retain_days' => (int) env('MYINVOIS_HISTORY_RETAIN_DAYS', 400),
    ],

    /*
    |--------------------------------------------------------------------------
    | MyInvois::check() -- the TIN check for forms
    |--------------------------------------------------------------------------
    |
    | check() answers what validate() answers, but never throws and says why:
    | valid, invalid (with a reason such as tin_format or not_matched), one of
    | LHDN's general TINs, or unavailable (LHDN could not be asked). See
    | docs/08-myinvois-tin-validation.md.
    |
    | Read RAW, on purpose: a missing key, a blank value and a value that is
    | not understood all take the default shown, and none of them throws.
    |
    */

    'tin_checker' => [
        /*
        | Refuse, without asking LHDN, what cannot be a TIN or an identifier:
        | a TIN that is not one or two letters then 8 to 11 digits, an NRIC
        | that is not 12 digits starting with a real date, an old-format SSM
        | number. Saves one of LHDN's 60 requests a minute and tells the buyer
        | what to fix. Default: true.
        */
        'check_format' => env('MYINVOIS_CHECK_FORMAT'),

        /*
        | LHDN's general TINs (EI00000000010, ...020, ...040) are accepted
        | without asking LHDN when the identifier fits them, because LHDN does
        | not document whether its validate endpoint answers for them. True
        | asks LHDN about them like any other TIN. Default: false.
        */
        'check_general_tins' => env('MYINVOIS_CHECK_GENERAL_TINS'),

        /*
        | Days a "yes" from LHDN is reused for the same TIN and identifier
        | instead of asking again. Needs the verdict record (MYINVOIS_AUDIT).
        | 0 always asks. Default: 0. At most 3650.
        */
        'reuse_verdict_days' => env('MYINVOIS_REUSE_VERDICT_DAYS'),
    ],

    /*
    |--------------------------------------------------------------------------
    | The buyer's e-invoice choice, the request window and the retry
    |--------------------------------------------------------------------------
    |
    | For an app that asks each buyer, before payment, whether they want an
    | e-invoice in their own name: EInvoice::choose() records the answer and
    | the details in its own table (publish `myinvois-migrations`), checks the
    | TIN, and retries a check LHDN could not answer. Nothing here does
    | anything until the app calls it. Every value is read through a default:
    | a missing, blank or unrecognised value uses the one named below.
    */

    'einvoice' => [
        /*
        | When a buyer's chance to ask for an e-invoice ends, counted from the
        | sale (its payment, or its invoice when it is invoiced first):
        |   month_end  the end of the calendar month of the sale (default)
        |   hours      EINVOICE_WINDOW_HOURS after it
        |   earlier    whichever of the two comes first
        */
        'window' => env('EINVOICE_WINDOW'),

        /*
        | Hours after the sale, for `hours` and `earlier`. Default: 24.
        | Kept between 1 and 744 (a month).
        */
        'window_hours' => env('EINVOICE_WINDOW_HOURS'),

        /*
        | The clock the month ends on. Default: Asia/Kuala_Lumpur.
        */
        'timezone' => env('EINVOICE_TIMEZONE'),

        /*
        | Whether a buyer who said no before paying may still ask afterwards,
        | themselves, while the window is open. Off, an app hides every
        | after-payment "Request e-invoice" button, link and line, and points
        | the buyer at the enquiry email instead. Default: false.
        */
        'request_after_payment' => env('EINVOICE_REQUEST_AFTER_PAYMENT'),

        /*
        | Where a buyer is told to write about payments and late e-invoice
        | requests, on the return page and in receipts. Empty shows no line.
        | Default: empty. The sentence is the `xero-bridge::einvoice.enquiry`
        | translation, so each language can be reworded.
        */
        'enquiry_email' => env('EINVOICE_ENQUIRY_EMAIL'),

        /*
        | When LHDN cannot be reached while the buyer checks their TIN: true
        | lets them pay anyway and retries the check; false keeps them on the
        | form until it passes or they untick the box. Default: true.
        */
        'proceed_when_unavailable' => env('EINVOICE_PROCEED_WHEN_UNAVAILABLE'),

        /*
        | Raise the invoice of a sale whose TIN is still unchecked as Awaiting
        | Approval, so an e-invoicing app that sends every approved invoice
        | does not send it with details LHDN may refuse. Approved by the retry
        | once the TIN passes (see approve_when_verified). Default: true.
        */
        'hold_unverified' => env('EINVOICE_HOLD_UNVERIFIED'),

        /*
        | Approve a held invoice in Xero as soon as its TIN passes. Off, the
        | app approves it on the EInvoiceTinVerified event. Default: true.
        */
        'approve_when_verified' => env('EINVOICE_APPROVE_WHEN_VERIFIED'),

        /*
        | Minutes between two tries of a check LHDN could not answer. The
        | retry stops at the end of the window. Default: 15. Kept between 5
        | and 1440. Schedule `myinvois:retry-tin-checks` at least this often.
        */
        'retry_every_minutes' => env('EINVOICE_RETRY_EVERY_MINUTES'),

        /*
        | Who is emailed when a check is given up at the end of the window or
        | refused on a retry, when a passed TIN could not be put on the
        | contact, and when a buyer's contact holds details the contact rules
        | did not let the package replace. Comma-separated. Empty sends
        | nothing; the events fire either way. Default: empty.
        */
        'finance_email' => env('EINVOICE_FINANCE_EMAIL'),

        /*
        | LHDN's classification code for each line, three digits as its code
        | list numbers them. A map only, for now: how the code reaches the
        | e-invoice depends on the app that submits it, so the package writes
        | nothing to Xero from it. Read with EInvoice::classificationFor().
        |
        |   default       any item not in the map. Default: 022 (Others).
        |   consolidated  the monthly consolidated e-invoice. Default: 004.
        |   items         item code => code: an array here, or in the env as
        |                 "WORKSHOP=010,BOOK=022". Default: none.
        */
        'classification' => [
            'default' => env('EINVOICE_CLASSIFICATION_DEFAULT'),
            'consolidated' => env('EINVOICE_CLASSIFICATION_CONSOLIDATED'),
            'items' => env('EINVOICE_CLASSIFICATION_ITEMS'),
        ],

        /*
        | The table of choices. A bare name; the connection adds its prefix.
        */
        'table' => env('EINVOICE_TABLE', 'einvoice_choices'),
    ],

    'database' => [
        'connection' => env('MYINVOIS_DB_CONNECTION'),   // null => default connection
    ],

    /*
    |--------------------------------------------------------------------------
    | HTTP
    |--------------------------------------------------------------------------
    |
    | `retries` is the TOTAL number of attempts, matching Laravel's Http::retry()
    | and the Xero side of this package. It covers connection-level failures and
    | 5xx ONLY:
    |
    |   400 is our own malformed request -- retrying sends the same bad request.
    |   404 is the ANSWER "no such TIN/ID pair" -- there is nothing to retry.
    |   429 carries Retry-After and belongs to the caller's queue, not to an
    |       inline sleep that pins a worker.
    |
    */

    'http' => [
        'timeout' => (int) env('MYINVOIS_HTTP_TIMEOUT', 30),

        'connect_timeout' => (int) env('MYINVOIS_HTTP_CONNECT_TIMEOUT', 10),

        'retries' => (int) env('MYINVOIS_HTTP_RETRIES', 3),

        'retry_base_ms' => (int) env('MYINVOIS_HTTP_RETRY_BASE_MS', 1000),
    ],

    /*
    |--------------------------------------------------------------------------
    | There is deliberately no TLS verification switch
    |--------------------------------------------------------------------------
    |
    | LHDN's own SDK documentation walks users through disabling SSL
    | verification when they hit "self signed certificate in certificate chain"
    | (cURL error 60). From PHP that is `verify => false`, and it turns a
    | statutory tax integration into one that accepts any certificate on the
    | path. This package will not offer that switch, so it cannot be reached
    | for at 5pm on a deadline.
    |
    | The actual fix for cURL error 60 is one of:
    |
    |   - point php.ini's `curl.cainfo` and `openssl.cafile` at a current
    |     cacert.pem, which is usually the whole problem on a stock XAMPP,
    |     MAMP or Windows PHP;
    |   - or, if your network inspects TLS, add that proxy's root CA to the
    |     system trust store so the chain genuinely validates.
    |
    */

];
