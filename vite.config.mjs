import { defineConfig } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';
import i18n from 'laravel-vue-i18n/vite'
import fs from 'node:fs'
import path from 'node:path'
import os from 'node:os'

// Validation wording is rendered by the server, so the browser never downloads it.
const serverOnlyTranslations = {
    name: 'server-only-translations',
    enforce: 'pre',
    transform(code, id) {
        if (!/[\\/]lang[\\/]php_\w+\.json$/.test(id)) return null
        const lines = Object.entries(JSON.parse(code)).filter(([key]) => !key.startsWith('validation'))
        return { code: JSON.stringify(Object.fromEntries(lines)), map: null }
    },
}

const domain = "lims-unleashed.test";
const homedir = os.homedir();
const valetCertificateDirectory = path.join(homedir, '.config', 'valet', 'Certificates');
const valetKeyPath = path.join(valetCertificateDirectory, `${domain}.key`);
const valetCertPath = path.join(valetCertificateDirectory, `${domain}.crt`);

function readPemFileIfValid(filePath, beginMarker) {
    if (!fs.existsSync(filePath)) {
        return null;
    }

    const content = fs.readFileSync(filePath, 'utf8').trim();

    if (!content.startsWith(`-----BEGIN ${beginMarker}-----`)) {
        return null;
    }

    return content;
}

const valetKey = readPemFileIfValid(valetKeyPath, 'PRIVATE KEY');
const valetCert = readPemFileIfValid(valetCertPath, 'CERTIFICATE');
const httpsConfig = valetKey && valetCert ? { key: valetKey, cert: valetCert } : undefined;
const devServerHost = process.env.VITE_DEV_SERVER_HOST || '0.0.0.0';
const hmrHost = process.env.VITE_DEV_SERVER_HMR_HOST || domain;

export default defineConfig({
    plugins: [
        laravel({
            input: ['resources/css/app.css', 'resources/js/app.js'],
            refresh: true,
            detectTls: domain,
            assets: ['resources/images/**', 'resources/fonts/**'],
        }),
        vue({
            template: {
                transformAssetUrls: {
                    base: null,
                    includeAbsolute: false,
                },
            },
        }),
        i18n(),
        serverOnlyTranslations,
    ],
    server: {
        https: httpsConfig,
        host: devServerHost,
        ws: {
            host: hmrHost,
        },
    },
    resolve: {
        alias: {
            'ziggy-js': '/vendor/tightenco/ziggy',
            // 'ziggy': '/vendor/tightenco/ziggy/src/js',
            // 'ziggy-vue': '/vendor/tightenco/ziggy/src/js/vue',
            '@': '/resources/js'
        },
    },
    optimizeDeps: {
        // Keep the renderer and type registrations on the same instance during development.
        include: [
            'vue3-apexcharts/core', 'apexcharts/core', 'apexcharts/bar', 'apexcharts/line',
            'apexcharts/donut', 'apexcharts/features/annotations', 'apexcharts/features/keyboard',
        ],
    },
});
