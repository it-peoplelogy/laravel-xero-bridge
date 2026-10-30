{{--
    The page /xero/connect shows when the connection cannot be started.

    Deliberately standalone, like the test console: no layout, no Vite, no
    Blade components, no CDN. One HTML document with inline CSS, so it renders
    the same in a Tailwind, Bootstrap or Inertia app, needs no build step, and
    still renders when the rest of the host is what is broken.

    It is returned by the controller itself rather than thrown to the host's
    exception handler, so it looks the same with APP_DEBUG on or off -- a
    stack trace never replaces it. Publish it with `--tag=xero-bridge-views`
    and edit resources/views/vendor/xero-bridge/connect-error.blade.php to give
    it your application's look; keep the variables below.

    $appName  the application's name
    $summary  one or two sentences saying what happened and who can fix it
    $detail   the specific setting to fix, or null when the cause is not safe
              to show (an unexpected failure)
    $retryUrl the page the visitor was on, to try again
    $homeUrl  where "Back" goes (routes.after_connect_redirect)
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex">
    <title>Xero connection &mdash; {{ $appName }}</title>
    <style>
        :root {
            --bg: #f4f5f7;
            --panel: #ffffff;
            --ink: #16191d;
            --muted: #5b6472;
            --line: #e2e5ea;
            --accent: #0b7fa8;
            --accent-ink: #ffffff;
            --warn: #8a5b00;
            --warn-bg: #fdf3e0;
            --warn-line: #f0d9a8;
            --radius: 12px;
        }

        @media (prefers-color-scheme: dark) {
            :root:not([data-theme="light"]) {
                --bg: #0e1116;
                --panel: #171b22;
                --ink: #e6eaf0;
                --muted: #9aa4b2;
                --line: #272d38;
                --accent: #13b5ea;
                --accent-ink: #06222c;
                --warn: #f3c46a;
                --warn-bg: #2b2210;
                --warn-line: #4a3a17;
            }
        }

        * { box-sizing: border-box; }

        html, body { margin: 0; min-height: 100%; }

        body {
            min-height: 100vh;
            min-height: 100dvh;
            display: grid;
            place-items: center;
            padding: 24px 16px;
            background: var(--bg);
            color: var(--ink);
            font: 15px/1.55 system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
        }

        .card {
            width: 100%;
            max-width: 520px;
            padding: 36px 32px;
            text-align: center;
            background: var(--panel);
            border: 1px solid var(--line);
            border-radius: var(--radius);
            box-shadow: 0 8px 30px rgba(0, 0, 0, 0.08);
        }

        .icon {
            width: 52px;
            height: 52px;
            margin: 0 auto 16px;
            color: var(--warn);
        }

        h1 {
            margin: 0 0 10px;
            font-size: 22px;
            line-height: 1.3;
            font-weight: 700;
        }

        .summary {
            margin: 0 auto 20px;
            max-width: 44ch;
            color: var(--muted);
        }

        .detail {
            margin: 0 0 20px;
            padding: 14px 16px;
            text-align: left;
            background: var(--warn-bg);
            border: 1px solid var(--warn-line);
            border-radius: 8px;
        }

        .detail strong {
            display: block;
            margin-bottom: 4px;
            color: var(--warn);
            font-size: 12px;
            letter-spacing: 0.04em;
            text-transform: uppercase;
        }

        .detail p {
            margin: 0;
            overflow-wrap: anywhere;
        }

        .note {
            margin: 0 0 24px;
            color: var(--muted);
            font-size: 13px;
        }

        .actions {
            display: flex;
            justify-content: center;
            gap: 12px;
            flex-wrap: wrap;
        }

        .btn {
            display: inline-flex;
            align-items: center;
            justify-content: center;
            min-height: 40px;
            padding: 9px 22px;
            border: 1px solid var(--accent);
            border-radius: 8px;
            background: var(--accent);
            color: var(--accent-ink);
            font-family: inherit;
            font-size: 14px;
            font-weight: 600;
            line-height: 1.4;
            text-decoration: none;
        }

        .btn:hover { filter: brightness(1.08); }

        .btn:focus-visible {
            outline: 3px solid var(--accent);
            outline-offset: 2px;
        }

        .btn-outline {
            background: transparent;
            color: var(--accent);
        }

        .btn-outline:hover { filter: none; background: var(--bg); }

        @media (max-width: 480px) {
            .card { padding: 28px 20px; }
            .btn { width: 100%; }
        }
    </style>
</head>
<body>
    <main class="card">
        <svg class="icon" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6"
             stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
            <path d="M10.3 3.9 1.8 18a2 2 0 0 0 1.7 3h17a2 2 0 0 0 1.7-3L13.7 3.9a2 2 0 0 0-3.4 0Z"/>
            <path d="M12 9v4"/>
            <path d="M12 17h.01"/>
        </svg>

        <h1>Xero could not be connected</h1>

        <p class="summary">{{ $summary }}</p>

        @if ($detail !== null)
            <div class="detail">
                <strong>What needs fixing</strong>
                <p>{{ $detail }}</p>
            </div>
        @endif

        <p class="note">Your existing Xero connection, if there is one, has not been changed.</p>

        <div class="actions">
            <a class="btn" href="{{ $retryUrl }}">Try again</a>
            <a class="btn btn-outline" href="{{ $homeUrl }}">Back to {{ $appName }}</a>
        </div>
    </main>
</body>
</html>
