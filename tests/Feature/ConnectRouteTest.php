<?php

declare(strict_types=1);

use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Peoplelogy\XeroBridge\OAuth\OAuthStateStore;

it('registers the routes when enabled', function () {
    expect(Route::has('xero-bridge.connect'))->toBeTrue()
        ->and(Route::has('xero-bridge.callback'))->toBeTrue();
});

it('redirects to Xero with the state stored in the session', function () {
    $response = $this->get('/xero/connect');

    $response->assertRedirect();

    $location = $response->headers->get('Location');
    parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

    expect($location)->toStartWith('https://login.xero.com/identity/connect/authorize')
        ->and($query['response_type'])->toBe('code')
        ->and($query['client_id'])->toBe('test-client-id')
        ->and($query['redirect_uri'])->toBe('https://example.test/xero/callback')
        ->and($query['state'])->not->toBeEmpty()
        ->and($query['scope'])->toContain('offline_access');

    // Scope separators must be %20, not '+': http_build_query's default
    // encoding would produce the latter and Xero wants the former.
    expect($location)->toContain('scope=openid%20profile')
        ->and($location)->not->toContain('scope=openid+profile');
});

it('treats a missing key as the default connection', function () {
    $this->get('/xero/connect');

    $entries = session('xero-bridge.oauth');

    expect($entries)->toHaveCount(1)
        ->and(reset($entries)['key'])->toBe('default');
});

it('stores the named key in the state entry', function () {
    // The key cannot travel in the callback URL -- Xero allows one registered
    // redirect_uri -- and must not travel in a query string an attacker could
    // set, so it rides in the session-side state entry.
    $this->get('/xero/connect/acme');

    $entries = session('xero-bridge.oauth');

    expect(reset($entries)['key'])->toBe('acme');
});

it('keeps both nonces when two tabs start the flow', function () {
    $this->get('/xero/connect/one');
    $this->get('/xero/connect/two');

    expect(session('xero-bridge.oauth'))->toHaveCount(2);
});

it('rejects a 127.0.0.1 redirect uri with the fix in the message', function () {
    config()->set('xero-bridge.redirect_uri', 'http://127.0.0.1:8000/xero/callback');

    // Xero's own error for this is uselessly vague. The page names the fix.
    $this->get('/xero/connect')
        ->assertStatus(500)
        ->assertSee('What needs fixing')
        ->assertSee('http://localhost');
});

it('allows http://localhost for testing', function () {
    config()->set('xero-bridge.redirect_uri', 'http://localhost:8000/xero/callback');

    $this->get('/xero/connect')->assertRedirect();
});

it('refuses to start without offline_access', function () {
    config()->set('xero-bridge.scopes', 'openid profile accounting.invoices');

    // Without it Xero issues no refresh token and the connection dies 30
    // minutes later -- so fail now, not then.
    $this->get('/xero/connect')
        ->assertStatus(500)
        ->assertSee('What needs fixing')
        ->assertSee('offline_access');
});

it('refuses to start without a client id', function () {
    config()->set('xero-bridge.client_id', null);

    $this->get('/xero/connect')
        ->assertStatus(500)
        ->assertSee('What needs fixing')
        ->assertSee('XERO_CLIENT_ID');
});

it('never calls Xero while starting the flow', function () {
    $this->get('/xero/connect');

    Http::assertNothingSent();
});

/*
| The connect-error page. The point of it: a misconfigured app shows a clean
| page that says what to fix, never a stack trace or a bare "Server Error",
| whatever APP_DEBUG says.
*/

it('shows a clean page, not an exception, when the configuration is wrong', function () {
    config()->set('xero-bridge.redirect_uri', 'http://pips.test/xero/callback');
    config()->set('app.name', 'PIPS');
    Log::spy();

    // withoutExceptionHandling() makes any exception that reaches the host's
    // handler fail the test, so this also proves nothing is thrown at all.
    $response = $this->withoutExceptionHandling()->get('/xero/connect/default');

    $response->assertStatus(500)
        ->assertSee('Xero could not be connected')
        ->assertSee('What needs fixing')
        ->assertSee('Xero requires an https redirect URI')
        ->assertSee('http://pips.test/xero/callback')
        ->assertSee('Your existing Xero connection, if there is one, has not been changed.')
        ->assertSee('Try again')
        ->assertSee('Back to PIPS');

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message) => str_contains($message, 'could not start'))
        ->once();
});

it('shows the same clean page with APP_DEBUG on', function () {
    // Handled in the controller, so the host's debug screen never replaces it.
    config()->set('app.debug', true);
    config()->set('xero-bridge.client_id', null);

    $this->get('/xero/connect')
        ->assertStatus(500)
        ->assertSee('Xero could not be connected')
        ->assertSee('XERO_CLIENT_ID')
        ->assertDontSee('Whoops')
        ->assertDontSee('Stack trace');
});

it('points Try again at the same url and Back at the after-connect destination', function () {
    config()->set('xero-bridge.client_id', null);
    config()->set('xero-bridge.routes.after_connect_redirect', '/admin/integrations');

    $this->get('/xero/connect/acme')
        ->assertSee('href="'.url('/xero/connect/acme').'"', false)
        ->assertSee('href="'.url('/admin/integrations').'"', false);
});

it('escapes the message it shows', function () {
    config()->set('xero-bridge.redirect_uri', 'http://127.0.0.1/"><script>alert(1)</script>');

    $this->get('/xero/connect')
        ->assertStatus(500)
        ->assertSee('Xero could not be connected')
        ->assertDontSee('<script>alert(1)</script>', false)
        ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
});

it('answers a client that asked for JSON with JSON', function () {
    config()->set('xero-bridge.client_id', null);

    $this->getJson('/xero/connect')
        ->assertStatus(500)
        ->assertJsonPath('message', fn (string $message) => str_contains($message, 'XERO_CLIENT_ID'));
});

it('shows a clean page, and reports, an unexpected failure without showing its cause', function () {
    Exceptions::fake();

    // A session store that cannot be written, which is not a configuration
    // problem and not something the page can explain.
    $session = Mockery::mock(Session::class);
    $session->shouldReceive('get')->andReturn([]);
    $session->shouldReceive('put')->andThrow(new RuntimeException('session backend exploded at 10.0.0.7'));
    $this->app->instance(OAuthStateStore::class, new OAuthStateStore($session));

    $this->get('/xero/connect')
        ->assertStatus(500)
        ->assertSee('Xero could not be connected')
        ->assertSee('Something unexpected stopped the connection from starting')
        ->assertDontSee('What needs fixing')
        ->assertDontSee('session backend exploded')
        ->assertDontSee('10.0.0.7');

    Exceptions::assertReported(fn (RuntimeException $e) => str_contains($e->getMessage(), 'session backend exploded'));
});

it('does not report a configuration problem as an application error', function () {
    Exceptions::fake();
    config()->set('xero-bridge.client_id', null);

    $this->get('/xero/connect')->assertStatus(500);

    Exceptions::assertNothingReported();
});

it('lets the host replace the page with a published view', function () {
    // The view namespace is the supported way to restyle it: a view in
    // resources/views/vendor/xero-bridge wins over the package's own.
    config()->set('xero-bridge.client_id', null);

    $path = resource_path('views/vendor/xero-bridge');
    File::ensureDirectoryExists($path);
    File::put($path.'/connect-error.blade.php', 'HOST PAGE: {{ $summary }}');

    try {
        $this->get('/xero/connect')
            ->assertStatus(500)
            ->assertSee('HOST PAGE: The connection to Xero has not been set up completely');
    } finally {
        File::deleteDirectory(resource_path('views/vendor'));
    }
});
