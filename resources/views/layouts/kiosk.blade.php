{{--
    The kiosk shell, for the kitchen dashboard (MM-14) on a tablet that nobody
    touches: no navigation, no footer.

    Light by day and dark in the evening, following the tablet's own dark mode
    (MM-34; it was dark all the time in MM-14). The reason for the dark board, no
    glare in the evening, is kept by the tablet's switch: set its dark mode to come
    on at sunset or at a time (docs/decisions.md, "What MM-34 decided").

    The tablet keeps one URL open for days, so this page has to recover by itself:

      - a poll answered with an error (a 419 once the session has lapsed, a 500
        while the app restarts) would normally put a "This page has expired" box
        or an error page in front of the dashboard, waiting for a tap. Here it is
        swallowed, and the page waits until the app answers again and reloads;
      - a poll that cannot reach the app at all (wifi, the machine off) is left
        alone: the next poll tries again, and the last good board stays up;
      - and whichever way the polls fail, once a few in a row have (the board's
        `data-stale-after-polls`), or none has got through for as long, the board's
        hidden "Last updated 3:42 pm" marker is shown (MM-27), so nobody cooks off a
        board that stopped changing. The next poll that gets through redraws it
        hidden.

    A reload while the app is down gets the error page, which has a copy of this
    recovery of its own (errors/kiosk-outage.blade.php, MM-27).

    This script is only on this layout. Links out of it are plain links, not
    `wire:navigate`, so it never rides along to the phone pages.
--}}
<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="h-full">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="theme-color" content="#f2f4f7" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#111418" media="(prefers-color-scheme: dark)">
    {{-- Added to a tablet's home screen, it opens full screen with no browser bar. --}}
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="default">

    <title>{{ isset($title) ? $title.' · '.config('app.name') : config('app.name') }}</title>

    @vite(['resources/css/app.css', 'resources/js/app.js'])
</head>
<body class="h-full bg-page font-sans text-ink antialiased dark:bg-night-page dark:text-night-ink">
    {{ $slot }}

    <script data-kiosk-recovery>
        (() => {
            const POLL_SECONDS = 30;
            let waiting = false;
            let failures = 0;
            let lastGood = Date.now();

            const marker = () => document.querySelector('[data-stale-marker]');
            const pollsAllowed = () => Number(marker()?.dataset.staleAfterPolls || 3);

            const showStale = () => marker()?.removeAttribute('hidden');

            const failed = () => {
                failures++;
                if (failures >= pollsAllowed()) showStale();
            };

            const succeeded = () => {
                failures = 0;
                lastGood = Date.now();
            };

            // A poll that neither answers nor fails (a hung connection) counts too.
            setInterval(() => {
                if (Date.now() - lastGood > (pollsAllowed() * POLL_SECONDS + 15) * 1000) showStale();
            }, 5000);

            // Ask for the page itself until the app answers, then reload it.
            const reloadWhenBack = () => {
                if (waiting) return;
                waiting = true;

                const knock = () => fetch(window.location.href, { cache: 'no-store' })
                    .then((response) => response.ok ? window.location.reload() : setTimeout(knock, 30000))
                    .catch(() => setTimeout(knock, 30000));

                setTimeout(knock, 5000);
            };

            const recover = () => window.Livewire.interceptRequest(({ onError, onFailure, onSuccess }) => {
                onSuccess(succeeded);
                onFailure(failed);
                onError(({ preventDefault }) => {
                    preventDefault();
                    failed();
                    reloadWhenBack();
                });
            });

            window.Livewire ? recover() : document.addEventListener('livewire:init', recover);
        })();
    </script>
</body>
</html>
