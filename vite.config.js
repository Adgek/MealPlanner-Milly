import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

// The font (Figtree) and the icons (Material Design Icons) are npm packages that
// resources/css/app.css imports, so Vite bundles them into public/build with the
// rest of the CSS. Nothing is fetched from a font or icon CDN, at build time or at
// home (MM-34).
export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
        tailwindcss(),
    ],
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
