/*
 * MM-30 mockups, direction C ("Smart home tiles"): the theme tokens, shared by every
 * C mockup so there is one copy of them. The real app will carry these in
 * resources/css/app.css (MM-34); this file is only for the throwaway mockups.
 *
 * - Dark follows the device (prefers-color-scheme), as the household chose.
 *   ?evening forces dark and ?day forces light, for screenshots.
 * - ?brand=cyan|paprika|basil|plum swaps the brand colour, to compare them.
 */
(() => {
    const params = new URLSearchParams(location.search);
    const dark = params.has('evening') || (!params.has('day') && matchMedia('(prefers-color-scheme: dark)').matches);
    if (dark) document.documentElement.classList.add('dark');

    const brands = {
        cyan: ['#03a9f4', '#0277bd'],
        paprika: ['#e8590c', '#c2410c'],
        basil: ['#2f855a', '#276749'],
        plum: ['#7e57c2', '#5e35b1'],
    };
    const [primary, primaryDeep] = brands[params.get('brand')] ?? brands.basil;

    document.write(`<style type="text/tailwindcss">
    @custom-variant dark (&:where(.dark, .dark *));

    @theme {
        --font-sans: 'Figtree', ui-sans-serif, system-ui, sans-serif;

        /* Surfaces and text: neutral, so colour can mean something. */
        --color-page: #f2f4f7;
        --color-card: #ffffff;
        --color-line: #e3e6ea;
        --color-ink: #141a21;
        --color-ink-soft: #5d6773;

        /* The brand: the logo, links, the primary button, focus rings, the current tab. */
        --color-primary: ${primary};
        --color-primary-deep: ${primaryDeep};

        /* What each colour means, everywhere: a tile's icon circle, a badge, a dot. */
        --color-dinner: #f4511e;
        --color-shop: #1e88e5;
        --color-prep: #fb8c00;
        --color-thaw: #00acc1;
        --color-kids: #fbc02d;
        --color-done: #43a047;
        --color-warn: #e53935;
        --color-me: #5c6bc0;
        --color-partner: #ec407a;
        --color-together: #26a69a;

        /* Evening surfaces. Accents stay the same. */
        --color-night-page: #111418;
        --color-night-card: #1c2026;
        --color-night-line: #2b313a;
        --color-night-ink: #e8ecf1;
        --color-night-soft: #9aa5b1;

        --radius-tile: 0.875rem;
    }

    @utility tile {
        @apply flex items-center gap-3 rounded-tile border border-line bg-card px-3 py-2.5 dark:border-night-line dark:bg-night-card;
    }
    @utility card {
        @apply rounded-tile border border-line bg-card dark:border-night-line dark:bg-night-card;
    }
    @utility section-title {
        @apply mb-2 flex items-center gap-2 font-semibold text-ink-soft dark:text-night-soft;
    }
    @utility soft {
        @apply text-ink-soft dark:text-night-soft;
    }
    @utility icon-dot {
        @apply grid shrink-0 place-items-center rounded-full;
    }
    </style>`);
})();
