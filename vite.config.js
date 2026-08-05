import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import { safeFileNames, wafSafeAssetsPlugin } from './scripts/waf-safe-assets.js';

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/js/app.js'],
            refresh: true,
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        // Fails the build if any emitted asset name would be 403'd by the prod
        // Cloudflare WAF. See scripts/waf-safe-assets.js for the why.
        wafSafeAssetsPlugin(),
    ],
    build: {
        rollupOptions: {
            output: {
                // A chunk/asset whose logical name embeds a WAF-blocked token
                // (e.g. lucide `sliders-horizontal`) is emitted hash-only so the
                // token never lands in a URL; everything else keeps its readable
                // name. Keeps the whole `*Horizontal` icon class safe for good.
                chunkFileNames: (chunkInfo) => safeFileNames(chunkInfo.name, '.js'),
                assetFileNames: (assetInfo) => safeFileNames(assetInfo.names?.[0] ?? '', '[extname]'),
            },
        },
    },
});
