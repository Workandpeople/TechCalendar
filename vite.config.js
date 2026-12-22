import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import tailwindcss from '@tailwindcss/vite';

export default defineConfig({
    plugins: [
        laravel({
            input: [
                'resources/css/app.css', 'resources/js/app.js', 'resources/js/chart.js',
                'resources/js/native-calendar-entry.js', 'resources/js/calendar-lab.js', 'resources/js/admin-performance.js',
                'resources/js/ign-maps.js', 'resources/js/mapbox-maps.js',
            ],
            refresh: true,
        }),
        tailwindcss(),
    ],
    worker: {
        rolldownOptions: {
            output: {
                // Production release manifests accept only alphanumeric, dash and underscore asset stems.
                entryFileNames: ({ name }) => `assets/${name.replace(/[^A-Za-z0-9_-]/g, '-')}-[hash].js`,
            },
        },
    },
    server: {
        watch: {
            ignored: ['**/storage/framework/views/**'],
        },
    },
});
