/*
 * Entrada ligera del Desafio en vivo (C15, T86): /live/{code}, /live/{code}/overlay y "no hay directo".
 * No carga app.js (Firebase, Alpine, Capacitor...): quien llega desde TikTok solo baja esto.
 */

function parseI18n(element) {
    try {
        return element.dataset.i18n ? JSON.parse(element.dataset.i18n) : {};
    } catch (error) {
        return {};
    }
}

// datetime-local -> ISO con zona: el servidor esta en UTC y el admin escribe su hora local.
// El input visible no lleva name; un hidden con el mismo nombre envia el ISO (T84).
function syncLocalDatetimes(root = document) {
    const pad = (n) => String(n).padStart(2, '0');
    root.querySelectorAll('input[data-local-datetime]').forEach((visible) => {
        const hidden = visible.form?.querySelector(`input[type="hidden"][name="${visible.dataset.localDatetime}"]`);
        if (!hidden) {
            return;
        }
        const initial = hidden.value ? new Date(hidden.value) : null;
        if (initial && !Number.isNaN(initial.getTime())) {
            visible.value = `${initial.getFullYear()}-${pad(initial.getMonth() + 1)}-${pad(initial.getDate())}T${pad(initial.getHours())}:${pad(initial.getMinutes())}`;
        }
        const sync = () => {
            const date = visible.value ? new Date(visible.value) : null;
            hidden.value = date && !Number.isNaN(date.getTime()) ? date.toISOString() : '';
            hidden.dispatchEvent(new Event('input', { bubbles: true }));
        };
        visible.addEventListener('input', sync);
        visible.addEventListener('change', sync);
    });
}

syncLocalDatetimes();

// T91: fechas de los listados en la hora local del dispositivo (igual que la app); el texto del servidor es el respaldo
function localizeTimes(root = document) {
    const formats = {
        long: new Intl.DateTimeFormat('es', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }),
        short: new Intl.DateTimeFormat('es', { day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' }),
    };
    root.querySelectorAll('time[data-local-time]').forEach((element) => {
        const date = new Date(element.getAttribute('datetime'));
        if (!Number.isNaN(date.getTime())) {
            element.textContent = (formats[element.dataset.localTime] || formats.long).format(date);
        }
    });
}

localizeTimes();

function failIsland(element) {
    element.classList.add('is-failed');
}

// Formulario de nombre (invitado): zona horaria, un solo envio y "Elegir otro nombre"
const joinForm = document.querySelector('[data-live-join]');
if (joinForm) {
    const timezone = joinForm.querySelector('input[name="timezone"]');
    try {
        if (timezone) {
            timezone.value = Intl.DateTimeFormat().resolvedOptions().timeZone || '';
        }
    } catch (error) {
        /* sin zona horaria: el backend usa la de por defecto */
    }
    joinForm.addEventListener('submit', (event) => {
        const button = joinForm.querySelector('button[type="submit"]');
        if (joinForm.dataset.sending === '1') {
            event.preventDefault();
            return;
        }
        joinForm.dataset.sending = '1';
        if (button) {
            button.setAttribute('aria-disabled', 'true');
            button.textContent = button.dataset.loadingText || button.textContent;
        }
    });
    document.querySelectorAll('[data-live-choose-name]').forEach((button) => {
        button.addEventListener('click', () => {
            const input = joinForm.querySelector('input[name="name"]');
            if (input) {
                input.focus();
                input.select();
            }
        });
    });
}

const gameMounts = document.querySelectorAll('[data-live-game]');
if (gameMounts.length > 0) {
    Promise.all([import('vue'), import('./components/LiveGame.vue')])
        .then(([{ createApp }, { default: LiveGame }]) => {
            gameMounts.forEach((element) => {
                const data = element.dataset;
                const target = document.createElement('div');
                element.prepend(target);
                createApp(LiveGame, {
                    stateUrl: data.stateUrl,
                    answerUrlTemplate: data.answerUrlTemplate,
                    startsAt: data.startsAt || null,
                    locale: data.locale || document.documentElement.lang || 'es',
                    i18n: parseI18n(element),
                    onReady: () => element.classList.add('is-ready'),
                }).mount(target);
                element.classList.add('is-mounted');
            });
        })
        .catch((error) => {
            gameMounts.forEach(failIsland);
            console.error('No se pudo cargar el juego:', error);
        });
}

const overlayMounts = document.querySelectorAll('[data-live-overlay]');
if (overlayMounts.length > 0) {
    Promise.all([import('vue'), import('./components/LiveOverlay.vue')])
        .then(([{ createApp }, { default: LiveOverlay }]) => {
            overlayMounts.forEach((element) => {
                const data = element.dataset;
                createApp(LiveOverlay, {
                    stateUrl: data.stateUrl,
                    joinUrl: data.joinUrl,
                    background: data.background === 'green' ? 'green' : 'transparent',
                    locale: data.locale || 'es',
                    i18n: parseI18n(element),
                }).mount(element);
            });
        })
        .catch((error) => {
            overlayMounts.forEach(failIsland);
            console.error('No se pudo cargar el overlay:', error);
        });
}

// T87: mando del directo (admin). Chunk aparte: los espectadores no lo descargan.
const controlMounts = document.querySelectorAll('[data-live-control]');
if (controlMounts.length > 0) {
    Promise.all([import('vue'), import('./components/LiveControl.vue')])
        .then(([{ createApp }, { default: LiveControl }]) => {
            controlMounts.forEach((element) => {
                let config = {};
                try {
                    config = JSON.parse(element.dataset.config || '{}');
                } catch (error) {
                    config = {};
                }
                const target = document.createElement('div');
                element.prepend(target);
                createApp(LiveControl, config).mount(target);
                element.classList.add('is-mounted');
            });
        })
        .catch((error) => {
            controlMounts.forEach(failIsland);
            console.error('No se pudo cargar el mando:', error);
        });
}
