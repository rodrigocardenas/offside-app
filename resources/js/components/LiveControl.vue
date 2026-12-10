<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref } from 'vue';

/*
 * Mando del directo (contrato C15 + Enmienda 1, T87). El operador tambien es el streamer:
 * una sola pantalla, usable con una mano en el movil o en una ventana estrecha junto a TikTok Live Studio.
 * Boton gigante "Lanzar siguiente" (POST next); "Revelar" solo si la pregunta no tiene correct_key.
 * Las acciones que no se pueden deshacer piden un segundo toque (confirmacion en el propio boton, 4 s).
 * Sondea control-state cada 2 s (pausa con la pestana oculta, backoff ante errores). Textos en espanol (admin).
 */

type Option = { key: string; label: string; pct?: number | null };
type AdminQuestion = {
    id: number;
    position: number;
    text: string;
    options: Option[];
    correct_key: string | null;
    auto_reveal: boolean;
    status: 'pending' | 'open' | 'closed' | 'revealed';
    duration_s: number;
    opened_at: string | null;
    closes_at: string | null;
    answers_count: number;
};
type ControlState = {
    session: { id: number; code: string; title: string; status: 'draft' | 'live' | 'ended'; overlay_url: string };
    question: null | { id: number; position: number; text: string; options: Option[]; status: 'open' | 'closed' | 'revealed'; opened_at: string; closes_at: string; correct_key: string | null };
    leaderboard: { rank: number; name: string; points: number }[];
    participants: number;
    join_url: string;
    counts: Record<string, number> | null;
    questions: AdminQuestion[];
    server_time: string;
};
type Winner = { rank: number; user_id: number; name: string; unique_id: string; points: number; correct: number; google_email: string | null; account_created_at: string | null; created_during_session: boolean };
type Draft = { text: string; options: string[]; correct_key: string; duration_s: number };

const props = defineProps<{
    urls: Record<string, string>;
    session: { title: string; starts_at: string | null; community_post_id: number | null };
    communityPosts: { id: number; title: string }[];
    playerUrl: string;
    overlayUrl: string;
}>();

const state = ref<ControlState | null>(null);
const connection = ref<'ok' | 'retrying' | 'session'>('ok');
const busy = ref<string | null>(null);
const flash = ref<{ kind: 'ok' | 'error'; text: string } | null>(null);
const armed = ref<string | null>(null);
const clockOffset = ref(0);
const nowMs = ref(Date.now());
const winners = ref<Winner[] | null>(null);
const winnersLoading = ref(false);
const editing = ref<number | 'new' | null>(null);
const draft = reactive<Draft>({ text: '', options: ['', '', '', ''], correct_key: '', duration_s: 20 });
const draftErrors = ref<Record<string, string>>({});
const settings = reactive({ title: props.session.title, starts_at: toLocalInput(props.session.starts_at), community_post_id: props.session.community_post_id ? String(props.session.community_post_id) : '' });
const settingsErrors = ref<Record<string, string>>({});

let pollTimer: number | undefined;
let tickTimer: number | undefined;
let armTimer: number | undefined;
let flashTimer: number | undefined;
let delay = 2000;
let stopped = false;

const url = (name: string, id?: number) => (id === undefined ? props.urls[name] : props.urls[name].replace('{question}', String(id)));

const status = computed(() => state.value?.session.status ?? 'draft');
const questions = computed(() => state.value?.questions ?? []);
const current = computed(() => {
    const q = state.value?.question;
    return q ? questions.value.find((item) => item.id === q.id) ?? null : null;
});
const nextPending = computed(() => questions.value.filter((q) => q.status === 'pending').sort((a, b) => a.position - b.position || a.id - b.id)[0] ?? null);
const remainingMs = computed(() => (current.value?.closes_at ? new Date(current.value.closes_at).getTime() - (nowMs.value + clockOffset.value) : 0));
const secondsLeft = computed(() => Math.max(0, Math.ceil(remainingMs.value / 1000)));
const currentStatus = computed(() => (current.value ? (current.value.status === 'open' && remainingMs.value <= 0 ? 'closed' : current.value.status) : null));
const counts = computed(() => state.value?.counts ?? {});
const totalAnswers = computed(() => Object.values(counts.value).reduce((sum, n) => sum + Number(n), 0) || current.value?.answers_count || 0);
const canReveal = computed(() => !!current.value && !current.value.correct_key && currentStatus.value !== 'revealed');
const pendingCount = computed(() => questions.value.filter((q) => q.status === 'pending').length);

// El proyecto no tiene resources/lang/es/validation.php: el servidor puede devolver la clave ("validation.required")
const VALIDATION_FALLBACK: Record<string, string> = {
    'validation.required': 'Este campo es obligatorio.',
    'validation.max.string': 'Es demasiado largo.',
    'validation.min.array': 'Faltan opciones (mínimo 2).',
    'validation.max.array': 'Sobran opciones (máximo 4).',
    'validation.integer': 'Tiene que ser un número.',
    'validation.min.numeric': 'El valor es demasiado pequeño.',
    'validation.max.numeric': 'El valor es demasiado grande.',
    'validation.date': 'Fecha no válida.',
    'validation.exists': 'No existe.',
    'validation.in': 'Valor no válido.',
};

function readableErrors(errors: Record<string, string[]>): Record<string, string> {
    return Object.fromEntries(
        Object.entries(errors).map(([field, messages]) => {
            const message = messages[0] ?? '';
            return [field.split('.')[0], message.startsWith('validation.') ? VALIDATION_FALLBACK[message] ?? 'Valor no válido.' : message];
        })
    );
}

function toLocalInput(iso: string | null): string {
    if (!iso) {
        return '';
    }
    const date = new Date(iso);
    const pad = (n: number) => String(n).padStart(2, '0');
    return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

function csrfToken(): string {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

async function call(method: string, target: string, body?: unknown): Promise<{ ok: boolean; status: number; data: any }> {
    try {
        const response = await fetch(target, {
            method,
            credentials: 'same-origin',
            cache: 'no-store',
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(method !== 'GET' ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken() } : {}),
            },
            body: body === undefined ? undefined : JSON.stringify(body),
        });
        const data = await response.json().catch(() => null);
        if (response.status === 401 || response.status === 419) {
            connection.value = 'session';
            stopped = true;
        }
        return { ok: response.ok, status: response.status, data };
    } catch {
        return { ok: false, status: 0, data: null };
    }
}

function apply(data: ControlState) {
    const server = new Date(data.server_time).getTime();
    if (!Number.isNaN(server)) {
        clockOffset.value = server - Date.now();
    }
    nowMs.value = Date.now();
    state.value = data;
}

async function poll() {
    window.clearTimeout(pollTimer);
    if (stopped) {
        return;
    }
    const result = await call('GET', url('controlState'));
    if (result.ok && result.data) {
        apply(result.data);
        connection.value = 'ok';
        delay = 2000;
    } else if (connection.value !== 'session') {
        connection.value = 'retrying';
        delay = Math.min(15000, delay * 2);
    }
    if (!stopped && document.visibilityState === 'visible') {
        pollTimer = window.setTimeout(poll, delay);
    }
}

function onVisibility() {
    if (document.visibilityState === 'visible') {
        poll();
    } else {
        window.clearTimeout(pollTimer);
    }
}

function say(kind: 'ok' | 'error', text: string) {
    flash.value = { kind, text };
    window.clearTimeout(flashTimer);
    flashTimer = window.setTimeout(() => (flash.value = null), 4000);
}

// Confirmacion en dos toques: el primero arma el boton, el segundo ejecuta
function confirmed(key: string): boolean {
    if (armed.value === key) {
        armed.value = null;
        window.clearTimeout(armTimer);
        return true;
    }
    armed.value = key;
    window.clearTimeout(armTimer);
    armTimer = window.setTimeout(() => (armed.value = null), 4000);
    return false;
}

async function action(key: string, target: string, body?: unknown, message?: string, needsConfirm = true) {
    if (busy.value || (needsConfirm && !confirmed(key))) {
        return;
    }
    busy.value = key;
    const result = await call('POST', target, body);
    busy.value = null;
    if (result.ok && result.data?.session) {
        apply(result.data);
        if (message) {
            say('ok', message);
        }
        navigator.vibrate?.(40);
    } else if (result.status !== 401 && result.status !== 419) {
        say('error', result.data?.message ?? 'No se pudo completar. Revisa la conexión.');
        poll();
    }
}

const start = () => action('start', url('start'), undefined, 'Directo empezado');
const end = () => action('end', url('end'), undefined, 'Directo terminado');
// "Lanzar siguiente": un toque si no hay pregunta abierta; dos si cortaria la abierta
const launchNext = () => action('next', url('next'), undefined, 'Pregunta lanzada', currentStatus.value === 'open');
const launch = (q: AdminQuestion) => action(`open-${q.id}`, url('questionOpen', q.id), undefined, `Pregunta ${q.position} lanzada`);
const closeNow = (q: AdminQuestion) => action(`close-${q.id}`, url('questionClose', q.id), undefined, 'Votación cerrada');
const reveal = (q: AdminQuestion, option: Option) => action(`reveal-${q.id}-${option.key}`, url('questionReveal', q.id), { correct_key: option.key }, `Revelada: ${option.key.toUpperCase()}`);

// ---- Preguntas ----
function openEditor(q: AdminQuestion | null) {
    draftErrors.value = {};
    editing.value = q ? q.id : 'new';
    draft.text = q?.text ?? '';
    draft.options = [0, 1, 2, 3].map((i) => q?.options[i]?.label ?? '');
    draft.correct_key = q?.correct_key ?? '';
    draft.duration_s = q?.duration_s ?? 20;
}

function payload(q: AdminQuestion | null, position?: number) {
    return {
        text: draft.text.trim(),
        options: draft.options.map((o) => o.trim()).filter(Boolean),
        correct_key: draft.correct_key || null,
        auto_reveal: !!draft.correct_key,
        duration_s: Number(draft.duration_s) || 20,
        ...(position !== undefined ? { position } : q ? { position: q.position } : {}),
    };
}

async function saveQuestion() {
    const q = editing.value === 'new' ? null : questions.value.find((item) => item.id === editing.value) ?? null;
    const body = payload(q);
    if (body.correct_key && ['a', 'b', 'c', 'd'].indexOf(body.correct_key) >= body.options.length) {
        draftErrors.value = { correct_key: 'La respuesta correcta tiene que ser una de las opciones escritas.' };
        return;
    }
    busy.value = 'save-question';
    const result = await call(q ? 'PUT' : 'POST', q ? url('questionUpdate', q.id) : url('questionStore'), body);
    busy.value = null;
    if (result.ok) {
        editing.value = null;
        say('ok', q ? 'Pregunta guardada' : 'Pregunta añadida');
        poll();
    } else if (result.status === 422 && result.data?.errors) {
        draftErrors.value = readableErrors(result.data.errors);
    } else {
        say('error', result.data?.message ?? 'No se pudo guardar la pregunta.');
    }
}

async function deleteQuestion(q: AdminQuestion) {
    if (busy.value || !confirmed(`delete-${q.id}`)) {
        return;
    }
    busy.value = `delete-${q.id}`;
    const result = await call('DELETE', url('questionDestroy', q.id));
    busy.value = null;
    say(result.ok ? 'ok' : 'error', result.ok ? 'Pregunta borrada' : result.data?.message ?? 'No se pudo borrar.');
    poll();
}

// Reordenar: intercambia la posicion con la pendiente vecina (solo pendientes)
async function move(q: AdminQuestion, direction: -1 | 1) {
    const pending = questions.value.filter((item) => item.status === 'pending').sort((a, b) => a.position - b.position || a.id - b.id);
    const index = pending.findIndex((item) => item.id === q.id);
    const other = pending[index + direction];
    if (!other || busy.value) {
        return;
    }
    busy.value = `move-${q.id}`;
    const body = (item: AdminQuestion, position: number) => ({
        text: item.text,
        options: item.options.map((o) => o.label),
        correct_key: item.correct_key,
        auto_reveal: item.auto_reveal,
        duration_s: item.duration_s,
        position,
    });
    const [a, b] = q.position === other.position ? [other.position + direction, q.position] : [other.position, q.position];
    const first = await call('PUT', url('questionUpdate', q.id), body(q, a));
    const second = first.ok ? await call('PUT', url('questionUpdate', other.id), body(other, b)) : first;
    busy.value = null;
    if (!second.ok) {
        say('error', second.data?.message ?? 'No se pudo reordenar.');
    }
    poll();
}

// ---- Sesion ----
async function saveSettings() {
    busy.value = 'settings';
    settingsErrors.value = {};
    const result = await call('PUT', url('sessionUpdate'), {
        title: settings.title.trim(),
        starts_at: settings.starts_at ? new Date(settings.starts_at).toISOString() : null,
        community_post_id: settings.community_post_id ? Number(settings.community_post_id) : null,
    });
    busy.value = null;
    if (result.ok) {
        say('ok', 'Datos del directo guardados');
        poll();
    } else if (result.status === 422 && result.data?.errors) {
        settingsErrors.value = readableErrors(result.data.errors);
    } else {
        say('error', 'No se pudo guardar.');
    }
}

async function deleteSession() {
    if (busy.value || !confirmed('delete-session')) {
        return;
    }
    busy.value = 'delete-session';
    const result = await call('DELETE', url('sessionDestroy'));
    busy.value = null;
    if (result.ok) {
        window.location.href = url('index');
    } else {
        say('error', result.data?.message ?? 'No se pudo borrar.');
    }
}

// ---- Ganadores ----
async function loadWinners() {
    winnersLoading.value = true;
    const result = await call('GET', url('winners'));
    winnersLoading.value = false;
    if (result.ok) {
        winners.value = result.data?.winners ?? [];
    } else {
        say('error', 'No se pudieron cargar los ganadores.');
    }
}

async function copy(text: string, message: string) {
    try {
        await navigator.clipboard.writeText(text);
        say('ok', message);
    } catch {
        window.prompt('Copia el texto:', text);
    }
}

function copyWinners() {
    if (!winners.value) {
        return;
    }
    const lines = winners.value.map((w) => [w.rank, w.name, w.unique_id, w.points, w.correct, w.google_email ?? '', w.created_during_session ? 'ALTA DURANTE EL DIRECTO' : ''].join('\t'));
    copy(['#\tNombre\tID\tPuntos\tAciertos\tGoogle\tAviso', ...lines].join('\n'), 'Ganadores copiados');
}

const overlayGreen = computed(() => `${props.overlayUrl}${props.overlayUrl.includes('?') ? '&' : '?'}bg=green`);
const maskedOverlay = computed(() => props.overlayUrl.replace(/key=[^&]+/, 'key=••••••'));

const statusLabel: Record<string, string> = { pending: 'Pendiente', open: 'Abierta', closed: 'Cerrada', revealed: 'Revelada', draft: 'Borrador', live: 'En directo', ended: 'Terminado' };

function pct(key: string): number {
    return totalAnswers.value > 0 ? Math.round(((counts.value[key] ?? 0) * 100) / totalAnswers.value) : 0;
}

onMounted(() => {
    document.addEventListener('visibilitychange', onVisibility);
    tickTimer = window.setInterval(() => (nowMs.value = Date.now()), 250);
    poll();
});

onBeforeUnmount(() => {
    stopped = true;
    window.clearTimeout(pollTimer);
    window.clearInterval(tickTimer);
    document.removeEventListener('visibilitychange', onVisibility);
});
</script>

<template>
    <div class="lc">
        <p class="lv-sr" aria-live="polite">{{ flash?.text }}</p>

        <!-- Cabecera fija: estado y numeros -->
        <header class="lc-top">
            <a class="lc-back" :href="url('index')" aria-label="Volver a los directos">‹</a>
            <div class="lc-top__title">
                <strong>{{ state?.session.title ?? session.title }}</strong>
                <span>{{ state?.session.code }} · {{ state ? state.participants : '…' }} jugando</span>
            </div>
            <span class="lc-status" :class="`lc-status--${status}`">{{ statusLabel[status] }}</span>
        </header>

        <p v-if="connection === 'retrying'" class="lc-banner">Sin conexión. Reintentando…</p>
        <p v-if="connection === 'session'" class="lc-banner lc-banner--error">Sesión caducada. <a href="" class="lv-link">Recargar</a></p>
        <p v-if="flash" class="lc-flash" :class="`lc-flash--${flash.kind}`" role="status">{{ flash.text }}</p>

        <div v-if="!state" class="lg-skeleton" aria-hidden="true"></div>

        <template v-else>
            <!-- Pregunta actual -->
            <section v-if="current" class="lc-card lc-now" :class="`lc-now--${currentStatus}`" aria-labelledby="lc-now-title">
                <div class="lc-now__head">
                    <span class="lc-chip">P{{ current.position }} · {{ statusLabel[currentStatus!] }}</span>
                    <span v-if="currentStatus === 'open'" class="lc-now__timer" role="timer" :aria-label="`${secondsLeft} segundos`">{{ secondsLeft }}s</span>
                    <span class="lc-now__total">{{ totalAnswers }} resp.</span>
                </div>
                <h2 id="lc-now-title" class="lc-now__text">{{ current.text }}</h2>
                <ul class="lc-counts">
                    <li v-for="option in current.options" :key="option.key" class="lc-count" :class="{ 'is-correct': (state.question?.correct_key ?? current.correct_key) === option.key }">
                        <span class="lc-count__bar" :style="{ width: `${pct(option.key)}%` }" aria-hidden="true"></span>
                        <span class="lc-count__key">{{ option.key.toUpperCase() }}</span>
                        <span class="lc-count__label">{{ option.label }}</span>
                        <span class="lc-count__n">{{ counts[option.key] ?? 0 }} · {{ pct(option.key) }}%</span>
                    </li>
                </ul>
                <p v-if="current.correct_key && currentStatus !== 'revealed'" class="lc-note">
                    Correcta: <strong>{{ current.correct_key.toUpperCase() }}</strong>{{ current.auto_reveal ? ' · se revela sola al acabar el tiempo' : '' }}
                </p>
                <div class="lc-row">
                    <button v-if="currentStatus === 'open'" type="button" class="lc-btn lc-btn--ghost" :class="{ 'is-armed': armed === `close-${current.id}` }" :disabled="!!busy" @click="closeNow(current)">
                        {{ armed === `close-${current.id}` ? 'Toca otra vez para cerrar' : 'Cerrar votación ya' }}
                    </button>
                </div>
                <div v-if="canReveal && (current.correct_key === null)" class="lc-reveal">
                    <p class="lc-note">Revelar: elige la respuesta correcta</p>
                    <div class="lc-reveal__opts">
                        <button
                            v-for="option in current.options"
                            :key="option.key"
                            type="button"
                            class="lc-btn lc-btn--reveal"
                            :class="{ 'is-armed': armed === `reveal-${current.id}-${option.key}` }"
                            :disabled="!!busy"
                            @click="reveal(current, option)"
                        >
                            <strong>{{ option.key.toUpperCase() }}</strong>
                            {{ armed === `reveal-${current.id}-${option.key}` ? 'Confirmar' : option.label }}
                        </button>
                    </div>
                </div>
            </section>
            <section v-else-if="status === 'live'" class="lc-card lc-empty">Ninguna pregunta lanzada todavía.</section>

            <!-- Enlaces -->
            <section class="lc-card">
                <h2 class="lc-h">Enlaces</h2>
                <div class="lc-link">
                    <span class="lc-link__label">Juego (para los espectadores)</span>
                    <code>{{ state.join_url || playerUrl }}</code>
                    <button type="button" class="lc-btn lc-btn--small" @click="copy(state.join_url || playerUrl, 'Enlace del juego copiado')">Copiar</button>
                </div>
                <div class="lc-link">
                    <span class="lc-link__label">Overlay (privado, lleva la clave)</span>
                    <code>{{ maskedOverlay }}</code>
                    <div class="lc-row">
                        <button type="button" class="lc-btn lc-btn--small" @click="copy(overlayUrl, 'Overlay (transparente) copiado')">Copiar transparente</button>
                        <button type="button" class="lc-btn lc-btn--small" @click="copy(overlayGreen, 'Overlay (croma verde) copiado')">Copiar croma</button>
                    </div>
                </div>
            </section>

            <!-- Preguntas -->
            <section class="lc-card">
                <div class="lc-h-row">
                    <h2 class="lc-h">Preguntas <small>{{ pendingCount }} pendientes de {{ questions.length }}</small></h2>
                    <button v-if="editing !== 'new'" type="button" class="lc-btn lc-btn--small" @click="openEditor(null)">+ Añadir</button>
                </div>

                <ol class="lc-qs">
                    <li v-for="(q, index) in questions" :key="q.id" class="lc-q" :class="[`lc-q--${q.status}`, { 'is-next': nextPending?.id === q.id, 'is-editing': editing === q.id }]">
                        <div class="lc-q__main">
                            <span class="lc-q__pos">{{ q.position }}</span>
                            <div class="lc-q__body">
                                <p class="lc-q__text">{{ q.text }}</p>
                                <p class="lc-q__meta">
                                    <span class="lc-chip" :class="`lc-chip--${q.status}`">{{ statusLabel[q.status] }}</span>
                                    {{ q.options.length }} opc. · {{ q.duration_s }}s ·
                                    {{ q.correct_key ? `correcta ${q.correct_key.toUpperCase()}${q.auto_reveal ? ' (auto)' : ''}` : 'predicción' }}
                                    <template v-if="q.status !== 'pending'"> · {{ q.answers_count }} resp.</template>
                                </p>
                            </div>
                        </div>
                        <div v-if="q.status === 'pending'" class="lc-q__actions">
                            <button v-if="status === 'live'" type="button" class="lc-btn lc-btn--small" :class="{ 'is-armed': armed === `open-${q.id}` }" :disabled="!!busy" @click="launch(q)">
                                {{ armed === `open-${q.id}` ? 'Confirmar' : 'Lanzar' }}
                            </button>
                            <button type="button" class="lc-icon" :disabled="!!busy || index === 0 || questions[index - 1]?.status !== 'pending'" aria-label="Subir" @click="move(q, -1)">↑</button>
                            <button type="button" class="lc-icon" :disabled="!!busy || questions[index + 1]?.status !== 'pending'" aria-label="Bajar" @click="move(q, 1)">↓</button>
                            <button type="button" class="lc-btn lc-btn--small lc-btn--ghost" @click="openEditor(q)">Editar</button>
                            <button type="button" class="lc-btn lc-btn--small lc-btn--danger" :class="{ 'is-armed': armed === `delete-${q.id}` }" :disabled="!!busy" @click="deleteQuestion(q)">
                                {{ armed === `delete-${q.id}` ? '¿Borrar?' : 'Borrar' }}
                            </button>
                        </div>
                    </li>
                </ol>

                <!-- Editor (nueva o edicion) -->
                <form v-if="editing !== null" class="lc-form lc-form--editor" @submit.prevent="saveQuestion">
                    <h3 class="lc-h3">{{ editing === 'new' ? 'Nueva pregunta' : `Editar pregunta ${questions.find((q) => q.id === editing)?.position}` }}</h3>
                    <label class="lc-field">
                        <span>Pregunta <small>{{ draft.text.length }}/140</small></span>
                        <textarea v-model="draft.text" maxlength="140" rows="2" required :aria-invalid="draftErrors.text ? 'true' : 'false'"></textarea>
                        <small v-if="draftErrors.text" class="lc-err">{{ draftErrors.text }}</small>
                    </label>
                    <div class="lc-field">
                        <span>Opciones (2 a 4)</span>
                        <label v-for="(label, i) in draft.options" :key="i" class="lc-opt-input">
                            <strong>{{ 'ABCD'[i] }}</strong>
                            <input v-model="draft.options[i]" maxlength="60" :required="i < 2" :aria-label="`Opción ${'ABCD'[i]}`">
                        </label>
                        <small v-if="draftErrors.options" class="lc-err">{{ draftErrors.options }}</small>
                    </div>
                    <div class="lc-grid2">
                        <label class="lc-field">
                            <span>Respuesta correcta (opcional)</span>
                            <select v-model="draft.correct_key">
                                <option value="">Sin respuesta (predicción)</option>
                                <option v-for="(label, i) in draft.options" v-show="label.trim()" :key="i" :value="'abcd'[i]">{{ 'ABCD'[i] }} · {{ label || '—' }}</option>
                            </select>
                            <small v-if="draftErrors.correct_key" class="lc-err">{{ draftErrors.correct_key }}</small>
                        </label>
                        <label class="lc-field">
                            <span>Duración (s)</span>
                            <input v-model.number="draft.duration_s" type="number" min="5" max="120" inputmode="numeric">
                            <small v-if="draftErrors.duration_s" class="lc-err">{{ draftErrors.duration_s }}</small>
                        </label>
                    </div>
                    <p class="lc-note">{{ draft.correct_key ? 'Se revelará sola al acabar el tiempo.' : 'Sin respuesta: se cierra sola y tendrás que revelarla tú.' }}</p>
                    <div class="lc-row">
                        <button type="submit" class="lc-btn" :disabled="busy === 'save-question'">{{ busy === 'save-question' ? 'Guardando…' : 'Guardar' }}</button>
                        <button type="button" class="lc-btn lc-btn--ghost" @click="editing = null">Cancelar</button>
                    </div>
                </form>
            </section>

            <!-- Ganadores -->
            <section class="lc-card">
                <div class="lc-h-row">
                    <h2 class="lc-h">Ganadores (top 20)</h2>
                    <button type="button" class="lc-btn lc-btn--small" :disabled="winnersLoading" @click="loadWinners">{{ winners ? 'Actualizar' : 'Ver' }}</button>
                </div>
                <p v-if="winnersLoading" class="lc-note">Cargando…</p>
                <template v-else-if="winners">
                    <p v-if="winners.length === 0" class="lc-note">Todavía nadie ha puntuado.</p>
                    <template v-else>
                        <ol class="lc-win">
                            <li v-for="w in winners" :key="w.user_id" class="lc-win__row" :class="{ 'is-suspect': w.created_during_session }">
                                <span class="lc-win__rank">{{ w.rank }}</span>
                                <div class="lc-win__who">
                                    <strong>{{ w.name }}</strong>
                                    <span>{{ w.unique_id }}<template v-if="w.google_email"> · {{ w.google_email }}</template></span>
                                    <span v-if="w.created_during_session" class="lc-win__flag">Alta durante el directo: revisar</span>
                                </div>
                                <span class="lc-win__pts">{{ w.points }}<small>{{ w.correct }} ac.</small></span>
                            </li>
                        </ol>
                        <button type="button" class="lc-btn lc-btn--ghost" @click="copyWinners">Copiar lista</button>
                    </template>
                </template>
            </section>

            <!-- Ajustes de la sesion -->
            <details class="lc-card lc-settings">
                <summary class="lc-h">Datos del directo</summary>
                <form class="lc-form" @submit.prevent="saveSettings">
                    <label class="lc-field">
                        <span>Título</span>
                        <input v-model="settings.title" maxlength="120" required>
                        <small v-if="settingsErrors.title" class="lc-err">{{ settingsErrors.title }}</small>
                    </label>
                    <label class="lc-field">
                        <span>Empieza (hora local)</span>
                        <input v-model="settings.starts_at" type="datetime-local">
                        <small v-if="settingsErrors.starts_at" class="lc-err">{{ settingsErrors.starts_at }}</small>
                    </label>
                    <label class="lc-field">
                        <span>Publicación de Comunidad (Próximo directo)</span>
                        <select v-model="settings.community_post_id">
                            <option value="">Ninguna</option>
                            <option v-for="post in communityPosts" :key="post.id" :value="String(post.id)">{{ post.title }}</option>
                        </select>
                    </label>
                    <button type="submit" class="lc-btn" :disabled="busy === 'settings'">Guardar datos</button>
                </form>
                <div class="lc-danger">
                    <button v-if="status === 'live'" type="button" class="lc-btn lc-btn--danger" :class="{ 'is-armed': armed === 'end' }" :disabled="!!busy" @click="end">
                        {{ armed === 'end' ? 'Toca otra vez: TERMINAR el directo' : 'Terminar directo' }}
                    </button>
                    <button v-if="status === 'draft'" type="button" class="lc-btn lc-btn--danger" :class="{ 'is-armed': armed === 'delete-session' }" :disabled="!!busy" @click="deleteSession">
                        {{ armed === 'delete-session' ? 'Toca otra vez para BORRAR' : 'Borrar este directo' }}
                    </button>
                </div>
            </details>
        </template>

        <!-- Mando: boton gigante fijo abajo (pulgar) -->
        <div v-if="state" class="lc-dock">
            <button v-if="status === 'draft'" type="button" class="lc-big" :class="{ 'is-armed': armed === 'start' }" :disabled="!!busy" @click="start">
                {{ armed === 'start' ? 'Toca otra vez para EMPEZAR' : 'Empezar directo' }}
                <small>{{ questions.length }} preguntas preparadas</small>
            </button>
            <button v-else-if="status === 'live' && nextPending" type="button" class="lc-big" :class="{ 'is-armed': armed === 'next' }" :disabled="!!busy" @click="launchNext">
                <template v-if="armed === 'next'">Hay una pregunta abierta: toca otra vez</template>
                <template v-else>Lanzar siguiente</template>
                <small>P{{ nextPending.position }} · {{ nextPending.text }}</small>
            </button>
            <p v-else-if="status === 'live'" class="lc-big lc-big--off">
                No quedan preguntas
                <small>Termina el directo en «Datos del directo»</small>
            </p>
            <p v-else class="lc-big lc-big--off">Directo terminado<small>Revisa los ganadores</small></p>
        </div>
    </div>
</template>
