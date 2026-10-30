<?php

declare(strict_types=1);

namespace Peoplelogy\XeroBridge\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Peoplelogy\XeroBridge\Exceptions\XeroConfigurationException;
use Peoplelogy\XeroBridge\OAuth\AuthorizationUrlBuilder;
use Peoplelogy\XeroBridge\OAuth\OAuthStateStore;
use Peoplelogy\XeroBridge\Support\XeroConfig;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Starts the consent flow.
 *
 * Everything that can be wrong in .env is validated HERE, before the user is
 * sent to Xero -- a missing offline_access scope or a 127.0.0.1 redirect URI
 * otherwise surfaces as a confusing failure much later.
 *
 * Whatever goes wrong, the visitor gets the connect-error page, never a 500
 * and never a stack trace: the callback already promises that, and the person
 * on this route is usually an administrator, not a developer. The page is
 * built HERE and returned, not thrown, because a thrown exception goes to the
 * host's handler -- which, with APP_DEBUG on, replaces any page with a debug
 * screen.
 */
final class XeroConnectController
{
    public function __construct(
        private readonly XeroConfig $config,
        private readonly AuthorizationUrlBuilder $urls,
        private readonly OAuthStateStore $state,
        private readonly LoggerInterface $logger,
    ) {}

    public function __invoke(Request $request, ?string $key = null): Response
    {
        try {
            return $this->start($request, $key);
        } catch (XeroConfigurationException $e) {
            // A setting is wrong. Not a bug, so not reported -- but the
            // message names the fix, and it carries no secret (that is
            // tested on every message the package builds), so it is what the
            // administrator is shown.
            $this->logger->warning('xero-bridge: the connect flow could not start; configuration is incomplete.', [
                'exception' => $e->getMessage(),
            ]);

            return $this->failed(
                $request,
                'The connection to Xero has not been set up completely on this server, so nothing was started. '
                .'This is a setting for the person who looks after the application. It is not something you did, '
                .'and signing in again will not help.',
                $e->getMessage(),
            );
        } catch (Throwable $e) {
            // The session store, the URL builder, anything. The cause is not
            // shown: it is unknown, and an unknown message can hold anything.
            report($e);

            return $this->failed(
                $request,
                'Something unexpected stopped the connection from starting. It has been logged. '
                .'Please try again in a moment, and if it happens again tell the person who looks after the application.',
            );
        }
    }

    private function start(Request $request, ?string $key): RedirectResponse
    {
        // An absent key means the default connection, so single-organisation
        // apps never have to think about connection names.
        $key = $key ?: $this->config->defaultConnection();

        // Throws XeroConfigurationException with an actionable message.
        $this->config->assertReadyToConnect();

        $returnTo = $this->config->get('routes.allow_return_to', false)
            ? $this->safeReturnTo($request->query('return_to'))
            : null;

        $state = $this->state->put($key, $returnTo);

        return redirect()->away($this->urls->build($state));
    }

    /**
     * The clean error page -- or, for a client that asked for JSON, the same
     * words as JSON. Status 500: the server is not set up to do this, and
     * nothing the visitor sends can change that.
     */
    private function failed(Request $request, string $summary, ?string $detail = null): Response
    {
        if ($request->expectsJson()) {
            return response()->json(['message' => $detail ?? $summary], 500);
        }

        $appName = trim((string) config('app.name', ''));

        return response()->view('xero-bridge::connect-error', [
            'appName' => $appName !== '' ? $appName : 'the application',
            'summary' => $summary,
            'detail' => $detail,
            'retryUrl' => $request->fullUrl(),
            'homeUrl' => url((string) $this->config->get('routes.after_connect_redirect', '/')),
        ], 500);
    }

    /**
     * Only same-host absolute paths. An unvalidated redirect target on an
     * authenticated route is an open redirect.
     */
    private function safeReturnTo(mixed $value): ?string
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        // "//evil.test" is protocol-relative and would leave the host.
        if (! str_starts_with($value, '/') || str_starts_with($value, '//')) {
            return null;
        }

        return $value;
    }
}
