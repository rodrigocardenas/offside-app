/**
 * Toasts globales (T115). API publica estable:
 * window.showSuccessToast / showErrorToast / showInfoToast / showWarningToast / showToast(msg, type, duration).
 *
 * - Sin dependencias: DOM propio, estilos `.oc-toast*` en resources/css/components.css (claro/oscuro).
 * - Maximo 3 visibles; un mismo mensaje no se repite mientras siga visible ni durante una ventana corta.
 * - role="status" (alert en errores), cierre al tocar, respeta prefers-reduced-motion (via CSS).
 */
const MAX_VISIBLE = 3;
const DEDUPE_MS = 4000;
const DURATIONS = { success: 3000, error: 4500, info: 3000, warning: 3500 };
const ICONS = {
    success: 'fa-circle-check',
    error: 'fa-circle-exclamation',
    info: 'fa-circle-info',
    warning: 'fa-triangle-exclamation',
};

const recent = new Map(); // clave tipo|texto -> timestamp
let container = null;

// Los mensajes no llevan emojis: el icono lo pone el toast
const clean = (message) =>
    String(message ?? '')
        .replace(/[\u{1F000}-\u{1FAFF}\u{2190}-\u{21FF}\u{2600}-\u{27BF}\u{FE0F}\u{200D}]/gu, '')
        .replace(/\s+/g, ' ')
        .trim();

function getContainer() {
    if (container && container.isConnected) {
        return container;
    }
    container = document.createElement('div');
    container.className = 'oc-toasts';
    container.setAttribute('aria-live', 'polite');
    document.body.appendChild(container);
    return container;
}

function dismiss(node) {
    if (!node || node.dataset.closing) {
        return;
    }
    node.dataset.closing = '1';
    node.classList.add('oc-toast--out');
    const remove = () => node.remove();
    node.addEventListener('animationend', remove, { once: true });
    setTimeout(remove, 400);
}

export const showToast = (message, type = 'info', duration) => {
    const text = clean(message);
    if (!text) {
        return;
    }
    const kind = ICONS[type] ? type : 'info';
    const now = Date.now();
    const key = `${kind}|${text}`;
    for (const [k, at] of recent) {
        if (now - at > DEDUPE_MS) {
            recent.delete(k);
        }
    }
    if (recent.has(key)) {
        return;
    }
    recent.set(key, now);

    const host = getContainer();
    const visible = host.querySelectorAll('.oc-toast:not([data-closing])');
    if (visible.length >= MAX_VISIBLE) {
        dismiss(visible[0]);
    }

    const node = document.createElement('div');
    node.className = `oc-toast oc-toast--${kind}`;
    node.setAttribute('role', kind === 'error' ? 'alert' : 'status');

    const icon = document.createElement('i');
    icon.className = `fas ${ICONS[kind]} oc-toast__icon`;
    icon.setAttribute('aria-hidden', 'true');
    const label = document.createElement('span');
    label.className = 'oc-toast__text';
    label.textContent = text;
    const ms = duration || DURATIONS[kind];
    const bar = document.createElement('span');
    bar.className = 'oc-toast__bar';
    bar.style.animationDuration = `${ms}ms`;
    bar.setAttribute('aria-hidden', 'true');

    node.append(icon, label, bar);
    node.addEventListener('click', () => dismiss(node));
    host.appendChild(node);
    setTimeout(() => dismiss(node), ms);
};

export const showSuccessToast = (message, duration) => showToast(message, 'success', duration);
export const showErrorToast = (message, duration) => showToast(message, 'error', duration);
export const showInfoToast = (message, duration) => showToast(message, 'info', duration);
export const showWarningToast = (message, duration) => showToast(message, 'warning', duration);

// Exponer globalmente para uso en templates inline
window.showSuccessToast = showSuccessToast;
window.showErrorToast = showErrorToast;
window.showInfoToast = showInfoToast;
window.showWarningToast = showWarningToast;
window.showToast = showToast;
