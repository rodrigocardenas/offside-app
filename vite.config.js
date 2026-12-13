import { defineConfig, loadEnv } from 'vite';
import laravel from 'laravel-vite-plugin';
import vue from '@vitejs/plugin-vue';

export default defineConfig(({ mode }) => {
    // Cargar variables de entorno basadas en el modo
    const env = loadEnv(mode, process.cwd(), '');

    return {
        plugins: [
            vue(),
            laravel({
                input: [
                    'resources/css/app.css',
                    'resources/js/app.js',
                    // T86: entrada ligera del Desafio en vivo (sin app.js)
                    'resources/css/live.css',
                    'resources/js/live.js',
                    'resources/css/live-admin.css',
                    'resources/css/admin.css',
                    'resources/js/community-admin.js'
                ],
                refresh: true,
            }),
        ],
        server: {
            // Usar variables de entorno con fallback a valores por defecto
            host: env.VITE_APP_URL ? new URL(env.VITE_APP_URL).hostname : '127.0.0.1',
            port: 5173,
            hmr: {
                host: env.VITE_APP_URL ? new URL(env.VITE_APP_URL).hostname : '127.0.0.1'
            },
        },
        build: {
            outDir: 'public/build',
            assetsDir: 'assets',
            manifest: true,
            rollupOptions: {
                input: {
                    app: 'resources/js/app.js',
                    css: 'resources/css/app.css',
                    live: 'resources/js/live.js',
                    'live-css': 'resources/css/live.css',
                    'live-admin-css': 'resources/css/live-admin.css',
                    'admin-css': 'resources/css/admin.css',
                    'community-admin': 'resources/js/community-admin.js'
                },
                output: {
                    // Vendor estable en su propio chunk (mejor cache entre despliegues). Vue NO entra:
                    // se carga con import() solo donde hay [data-featured-public-group].
                    manualChunks(id) {
                        const normalized = id.replace(/\\/g, '/');
                        if (/node_modules\/(alpinejs|axios|@capacitor|toastify-js)\//.test(normalized)) {
                            return 'vendor';
                        }
                    },
                    assetFileNames: (assetInfo) => {
                        // Mover los íconos a la raíz de public
                        if (assetInfo.name && /^(logo-offside-).*(\.(png|svg|jpg|jpeg|webp|gif))$/.test(assetInfo.name)) {
                            return `images/[name][extname]`;
                        }
                        return 'assets/[name]-[hash][extname]';
                    }
                }
            }
        }
    };
});
