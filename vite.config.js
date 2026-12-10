import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/css/tema-tinta.css',
                'resources/css/tema-tinta-buku-saku.css',
                'resources/css/tema-tinta-monitoring.css',
                'resources/js/app.js',
                'resources/css/workspace-v2.css',
                'resources/js/workspace-v2/app.js',
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
});
