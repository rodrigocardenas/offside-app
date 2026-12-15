/**
 * Manejador del botón back de Android para Capacitor
 * Sincroniza el comportamiento nativo de Android con el historial del navegador
 */

import { closeTopLayer } from './layers';

const ROOT_PATH = '/groups';
const EXIT_WINDOW_MS = 2000;

class AndroidBackButtonHandler {
    constructor() {
        this.isInitialized = false;
        this.lastRootBack = 0;
        this.init();
    }

    /**
     * Inicializar el manejador del botón back
     */
    async init() {
        // Solo inicializar en Capacitor/Android
        if (!this.isCapacitorApp()) {
            console.log('[AndroidBackButton] No estamos en Capacitor, no inicializando');
            return;
        }

        try {
            // Obtener el módulo de Capacitor dinamicamente
            const { App } = window.Capacitor?.Plugins || {};

            if (!App) {
                console.error('[AndroidBackButton] App plugin no disponible. Plugins:',
                    Object.keys(window.Capacitor?.Plugins || {}).join(', '));
                return;
            }

            console.log('[AndroidBackButton] App plugin disponible, agregando listener...');

            // Escuchar el evento del botón back
            App.addListener('backButton', async (event) => {
                await this.handleBackButton();
            });

            this.isInitialized = true;
            console.log('[AndroidBackButton] Manejador inicializado correctamente');
        } catch (error) {
            console.error('[AndroidBackButton] Error al inicializar:', error);
        }
    }

    /**
     * Detectar si la app está corriendo en Capacitor
     */
    isCapacitorApp() {
        // En Capacitor (nativo), simplemente window.Capacitor existe
        // No necesitamos llamar a isNativePlatform() que puede no estar disponible
        const hasCapacitor = typeof window.Capacitor !== 'undefined';
        if (hasCapacitor) {
            console.log('[AndroidBackButton] Capacitor detectado. Plugins disponibles:',
                Object.keys(window.Capacitor?.Plugins || {}).join(', '));
        }
        return hasCapacitor;
    }

    /**
     * Estrategia (ver docs/NAVEGACION_Y_DEEP_LINKS.md):
     *  1. Si hay un modal u hoja abierta, se cierra.
     *  2. En la raiz (lista de grupos), doble pulsacion para salir.
     *  3. En otra pantalla, se vuelve atras en el historial (o a la raiz si no hay historial).
     */
    async handleBackButton() {
        if (closeTopLayer()) {
            return;
        }

        if (this.isRoot()) {
            const now = Date.now();
            if (now - this.lastRootBack < EXIT_WINDOW_MS) {
                try {
                    await window.Capacitor?.Plugins?.App?.exitApp();
                } catch (error) {
                    console.error('[AndroidBackButton] Error al salir:', error);
                }
                return;
            }
            this.lastRootBack = now;
            this.showExitHint();
            return;
        }

        if (window.history.length > 1) {
            window.history.back();
        } else {
            window.location.href = ROOT_PATH;
        }
    }

    isRoot() {
        const path = window.location.pathname.replace(/\/+$/, '') || '/';
        return path === '/' || path === ROOT_PATH;
    }

    showExitHint() {
        const message = (document.documentElement.lang || '').toLowerCase().startsWith('en')
            ? 'Press back again to exit'
            : 'Presiona atrás otra vez para salir';
        if (typeof window.showInfoToast === 'function') {
            window.showInfoToast(message, EXIT_WINDOW_MS);
        }
    }
}

// Inicializar cuando el módulo se cargue
if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', () => {
        window.OffsideBackHandler = new AndroidBackButtonHandler();
    });
} else {
    window.OffsideBackHandler = new AndroidBackButtonHandler();
}

export default AndroidBackButtonHandler;
