import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';

export default defineConfig({
    // Preserve Vite 5's browser baseline while upgrading the build engine.
    build: { target: ['es2020', 'edge88', 'firefox78', 'chrome87', 'safari14'] },
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
        }),
    ],
});
