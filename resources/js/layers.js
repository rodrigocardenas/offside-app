/**
 * T102: pila comun de capas cerrables (modales, hojas, paneles) para el boton atras de Android.
 *
 * - Las islas Vue registran su capa al abrirse: `const off = registerLayer(() => close())` y llaman a `off()` al cerrarse.
 * - Los modales Blade (`.app-modal`, que se abren/cierran con style.display) se detectan solos: si hay alguno visible,
 *   atras lo oculta (mismo efecto que su boton de cerrar).
 * - `closeTopLayer()` devuelve true si cerro algo (el boton atras entonces no navega).
 */
const layers = [];

export function registerLayer(close) {
    const entry = { close };
    layers.push(entry);
    return () => {
        const index = layers.indexOf(entry);
        if (index !== -1) {
            layers.splice(index, 1);
        }
    };
}

function visibleBladeModals() {
    return Array.from(document.querySelectorAll('.app-modal')).filter((el) => {
        const display = getComputedStyle(el).display;
        return display !== 'none' && el.getClientRects().length > 0;
    });
}

export function closeTopLayer() {
    const entry = layers[layers.length - 1];
    if (entry) {
        try {
            entry.close();
        } catch (error) {
            console.error('[Layers] Error al cerrar capa:', error);
        }
        return true;
    }
    const modals = visibleBladeModals();
    if (modals.length > 0) {
        modals[modals.length - 1].style.display = 'none';
        return true;
    }
    return false;
}

window.OffsideLayers = { registerLayer, closeTopLayer };
