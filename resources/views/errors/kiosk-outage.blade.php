{{--
    What the kitchen tablet gets when it loads /dashboard while the app cannot answer
    (MM-27, from the MM-14 review): the database down, the app restarting.

    The board's own recovery script lives on the board, so a reload in an outage
    used to land on Laravel's error page and stay there until someone tapped it. This
    page is the same recovery on its own: it asks for the board every 30 seconds and
    loads it the moment it answers. Nothing here touches the database, the session or
    the built assets, since any of them may be what is down.

    Because it cannot load the built CSS, this is the one view that writes the theme's
    colours as values (resources/css/app.css: page, ink, ink-soft and their evening
    partners). Light by day, dark by the tablet's own switch, like the board (MM-34).

    A tablet that cannot reach the machine at all gets its browser's own page, which
    the app cannot change; docs/demos/MM-27.md says so.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#f2f4f7" media="(prefers-color-scheme: light)">
    <meta name="theme-color" content="#111418" media="(prefers-color-scheme: dark)">
    <title>Kitchen dashboard · waiting for the app</title>
    <style>
        html, body { height: 100%; margin: 0; }
        :root { color-scheme: light dark; --page: #f2f4f7; --ink: #141a21; --soft: #5d6773; }
        @media (prefers-color-scheme: dark) {
            :root { --page: #111418; --ink: #e8ecf1; --soft: #9aa5b1; }
        }
        body {
            display: flex; flex-direction: column; justify-content: center; gap: 1rem;
            padding: 0 4rem; background: var(--page); color: var(--ink);
            font-family: ui-sans-serif, system-ui, -apple-system, "Segoe UI", Roboto, sans-serif;
        }
        h1 { margin: 0; font-size: 3rem; line-height: 1.15; }
        p { margin: 0; font-size: 1.5rem; color: var(--soft); }
    </style>
</head>
<body>
    <h1>The kitchen board cannot reach the app just now.</h1>
    <p>It will come back by itself as soon as the app answers. Nothing to tap.</p>
    <p data-tried>Trying again every 30 seconds.</p>

    <script data-kiosk-recovery>
        (() => {
            const knock = () => fetch(window.location.href, { cache: 'no-store' })
                .then((response) => response.ok ? window.location.reload() : setTimeout(knock, 30000))
                .catch(() => setTimeout(knock, 30000));

            setTimeout(knock, 30000);
        })();
    </script>
</body>
</html>
