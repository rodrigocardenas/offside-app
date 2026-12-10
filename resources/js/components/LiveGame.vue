<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';

/*
 * Desafio en vivo, jugador (contrato C15 + Enmienda 1, T86).
 * Sondea GET state cada 2 s (pausa con la pestana oculta, backoff ante errores) y responde con
 * POST answer. La hora de servidor (server_time) corrige el reloj del movil para la cuenta atras.
 * Sin textos de premios (Enmienda 1).
 */

type Option = { key: string; label: string; pct: number | null };
type Question = {
    id: number;
    position: number;
    text: string;
    options: Option[];
    status: 'open' | 'closed' | 'revealed';
    opened_at: string;
    closes_at: string;
    correct_key: string | null;
    my_answer: string | null;
    my_points: number | null;
};
type State = {
    session: { code: string; title: string; status: 'draft' | 'live' | 'ended' };
    question: Question | null;
    me: { user_id: number; name: string; unique_id: string; points: number; rank: number | null; answered: number };
    leaderboard: { rank: number; name: string; points: number; is_me: boolean }[];
    participants: number;
    server_time: string;
};

const props = defineProps<{
    stateUrl: string;
    answerUrlTemplate: string;
    startsAt: string | null;
    locale: string;
    i18n: Record<string, string>;
    onReady?: () => void;
    onFallback?: (show: boolean) => void;
}>();

const t = new Proxy(props.i18n, { get: (target, key: string) => target[key] ?? key });
const tr = (key: string, params: Record<string, string | number>) =>
    Object.entries(params).reduce((text, [name, value]) => text.replace(`:${name}`, String(value)), t[key]);

const POLL_MS = 2000;
const MAX_BACKOFF_MS = 15000;

const state = ref<State | null>(null);
const connection = ref<'ok' | 'retrying' | 'session'>('ok');
const clockOffset = ref(0);
const nowMs = ref(Date.now());
const localAnswers = reactive<Record<number, string>>({});
const sending = ref<string | null>(null);
const answerError = ref('');
const showBoard = ref(false);
const copied = ref(false);
const shownPoints = ref(0);
const announcement = ref('');

let pollTimer: number | undefined;
let tickTimer: number | undefined;
let delay = POLL_MS;
let stopped = false;
let inFlight = false;

const numberFormat = new Intl.NumberFormat(props.locale || 'es');
const timeFormat = new Intl.DateTimeFormat(props.locale || 'es', { weekday: 'long', day: 'numeric', month: 'long', hour: '2-digit', minute: '2-digit' });

const question = computed(() => state.value?.question ?? null);
const me = computed(() => state.value?.me ?? null);
const status = computed(() => state.value?.session.status ?? 'draft');
const myAnswer = computed(() => (question.value ? question.value.my_answer ?? localAnswers[question.value.id] ?? null : null));
const remainingMs = computed(() => (question.value ? new Date(question.value.closes_at).getTime() - (nowMs.value + clockOffset.value) : 0));
const totalMs = computed(() => (question.value ? new Date(question.value.closes_at).getTime() - new Date(question.value.opened_at).getTime() : 1));
const secondsLeft = computed(() => Math.max(0, Math.ceil(remainingMs.value / 1000)));
const isOpen = computed(() => question.value?.status === 'open' && remainingMs.value > 0);
const progress = computed(() => Math.min(1, Math.max(0, remainingMs.value / Math.max(1, totalMs.value))));
const phase = computed(() => {
    if (!state.value) {
        return 'loading';
    }
    if (status.value === 'ended') {
        return 'ended';
    }
    if (status.value === 'draft') {
        return 'draft';
    }
    if (!question.value) {
        return 'waiting';
    }
    if (question.value.status === 'revealed') {
        return 'revealed';
    }
    return isOpen.value ? 'open' : 'closed';
});
const result = computed(() => {
    const q = question.value;
    if (!q || q.status !== 'revealed') {
        return null;
    }
    if (!myAnswer.value) {
        return 'none';
    }
    return myAnswer.value === q.correct_key ? 'correct' : 'wrong';
});
const correctLabel = computed(() => question.value?.options.find((option) => option.key === question.value?.correct_key)?.label ?? '');

function csrfToken(): string {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

async function poll() {
    if (stopped || inFlight) {
        return;
    }
    inFlight = true;
    try {
        const response = await fetch(props.stateUrl, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            cache: 'no-store',
        });
        if (response.status === 401 || response.status === 419) {
            connection.value = 'session';
            stopped = true;
            return;
        }
        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }
        const body: State = await response.json();
        const server = new Date(body.server_time).getTime();
        if (!Number.isNaN(server)) {
            clockOffset.value = server - Date.now();
        }
        nowMs.value = Date.now();
        state.value = body;
        connection.value = 'ok';
        delay = POLL_MS;
        props.onReady?.();
        if (body.session.status === 'ended') {
            stopped = true;
            showBoard.value = true;
        }
    } catch {
        connection.value = 'retrying';
        delay = Math.min(MAX_BACKOFF_MS, delay * 2);
    } finally {
        inFlight = false;
        schedule();
    }
}

function schedule() {
    window.clearTimeout(pollTimer);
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

async function answer(option: Option) {
    const q = question.value;
    if (!q || !isOpen.value || myAnswer.value || sending.value) {
        return;
    }
    sending.value = option.key;
    answerError.value = '';
    localAnswers[q.id] = option.key; // confirmacion visual inmediata
    navigator.vibrate?.(30);
    try {
        const response = await fetch(props.answerUrlTemplate.replace('{question}', String(q.id)), {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': csrfToken(),
            },
            body: JSON.stringify({ option_key: option.key }),
        });
        if (response.ok) {
            announcement.value = t.answer_sent;
            return;
        }
        const body = await response.json().catch(() => null);
        if (response.status === 422 && body?.error === 'already_answered') {
            announcement.value = t.error_already; // se queda la del servidor en el siguiente sondeo
            delete localAnswers[q.id];
            poll();
            return;
        }
        delete localAnswers[q.id];
        if (response.status === 401 || response.status === 419) {
            connection.value = 'session';
            stopped = true;
        } else if (response.status === 422) {
            answerError.value = body?.error === 'closed' ? t.error_closed : body?.error === 'invalid_option' ? t.error_invalid : t.error_answer;
        } else {
            answerError.value = t.error_answer;
        }
    } catch {
        delete localAnswers[q.id];
        answerError.value = t.error_answer;
    } finally {
        sending.value = null;
    }
}

// Puntos ganados: cuenta animada al revelarse
watch(
    () => (question.value?.status === 'revealed' ? `${question.value.id}:${question.value.my_points ?? 0}` : null),
    (key, previous) => {
        if (!key || key === previous) {
            return;
        }
        const target = question.value?.my_points ?? 0;
        announcement.value = result.value === 'correct' ? `${t.correct} ${tr('points_won', { points: target })}` : result.value === 'wrong' ? t.wrong : t.no_answer;
        if (target <= 0 || window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
            shownPoints.value = target;
            return;
        }
        const start = performance.now();
        const step = (time: number) => {
            const k = Math.min(1, (time - start) / 900);
            shownPoints.value = Math.round(target * (1 - Math.pow(1 - k, 3)));
            if (k < 1) {
                requestAnimationFrame(step);
            }
        };
        shownPoints.value = 0;
        requestAnimationFrame(step);
    }
);

watch(
    () => question.value?.id,
    () => {
        answerError.value = '';
    }
);

async function copyId() {
    if (!me.value) {
        return;
    }
    try {
        await navigator.clipboard.writeText(me.value.unique_id);
        copied.value = true;
        announcement.value = t.copied;
        window.setTimeout(() => (copied.value = false), 1800);
    } catch {
        /* sin portapapeles: el ID sigue visible */
    }
}

function optionClass(option: Option) {
    const q = question.value;
    const mine = myAnswer.value === option.key;
    return {
        'is-mine': mine,
        'is-correct': q?.status === 'revealed' && q.correct_key === option.key,
        'is-wrong': q?.status === 'revealed' && mine && q.correct_key !== option.key,
        'is-dim': (!!myAnswer.value && !mine && phase.value === 'open') || (q?.status === 'revealed' && q.correct_key !== option.key && !mine),
    };
}

function reloadPage() {
    window.location.reload();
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
    <div class="lg" :aria-busy="phase === 'loading' ? 'true' : 'false'">
        <p class="lv-sr" aria-live="polite">{{ announcement }}</p>

        <!-- Mis datos: siempre visibles -->
        <div v-if="me" class="lg-me" role="group" :aria-label="me.name">
            <div class="lg-me__stat">
                <span class="lg-me__label">{{ t.my_points }}</span>
                <strong class="lg-me__value">{{ numberFormat.format(me.points) }}</strong>
            </div>
            <div class="lg-me__stat">
                <span class="lg-me__label">{{ t.my_rank }}</span>
                <strong class="lg-me__value">{{ me.rank ? `#${me.rank}` : '—' }}</strong>
            </div>
            <button type="button" class="lg-me__stat lg-me__id" :aria-label="`${t.my_id}: ${me.unique_id}. ${t.copy_id}`" @click="copyId">
                <span class="lg-me__label">{{ copied ? t.copied : t.my_id }}</span>
                <strong class="lg-me__value lg-me__value--id">{{ me.unique_id }}</strong>
            </button>
        </div>

        <p v-if="connection === 'retrying'" class="lg-banner" role="status">{{ t.error_network }}</p>
        <div v-if="connection === 'session'" class="lg-banner lg-banner--error" role="alert">
            <span>{{ t.error_session }}</span>
            <button type="button" class="lg-chip" @click="reloadPage">{{ t.reload }}</button>
        </div>

        <!-- Estado principal -->
        <section class="lg-stage" :class="`lg-stage--${phase}`" aria-live="polite">
            <div v-if="phase === 'loading'" class="lg-skeleton" aria-hidden="true"></div>

            <div v-else-if="phase === 'draft'" class="lg-wait">
                <span class="lg-wait__pulse" aria-hidden="true"></span>
                <h2 class="lg-h">{{ t.not_started_title }}</h2>
                <p class="lg-p">{{ t.not_started_text }}</p>
                <p v-if="startsAt" class="lg-p lg-p--strong">{{ tr('starts_at', { time: timeFormat.format(new Date(startsAt)) }) }}</p>
            </div>

            <div v-else-if="phase === 'waiting'" class="lg-wait">
                <span class="lg-wait__pulse" aria-hidden="true"></span>
                <h2 class="lg-h">{{ t.waiting_title }}</h2>
                <p class="lg-p">{{ t.waiting_text }}</p>
            </div>

            <div v-else-if="phase === 'ended'" class="lg-end">
                <h2 class="lg-h lg-h--big">{{ t.ended_title }}</h2>
                <p v-if="me && me.rank && me.points > 0" class="lg-end__rank">
                    <span>{{ tr('ended_rank', { rank: `#${me.rank}` }) }}</span>
                    <small>{{ tr('ended_points', { points: numberFormat.format(me.points) }) }}</small>
                </p>
                <p v-else class="lg-p">{{ t.ended_no_rank }}</p>
                <p v-if="me" class="lg-end__id">{{ t.my_id }}: <strong>{{ me.unique_id }}</strong></p>
                <p class="lg-p">{{ t.ended_follow }}</p>
            </div>

            <!-- Pregunta (abierta, cerrada o revelada) -->
            <div v-else-if="question" class="lg-q">
                <div class="lg-q__top">
                    <span class="lg-q__n">{{ tr('question_n', { n: question.position }) }}</span>
                    <span v-if="phase === 'open'" class="lg-q__timer" role="timer" :aria-label="tr('seconds_left', { s: secondsLeft })">
                        <svg viewBox="0 0 36 36" aria-hidden="true">
                            <circle cx="18" cy="18" r="15.5" class="lg-q__ring-bg" />
                            <circle cx="18" cy="18" r="15.5" class="lg-q__ring" :class="{ 'is-low': secondsLeft <= 5 }" :style="{ strokeDashoffset: String(97.4 * (1 - progress)) }" />
                        </svg>
                        <strong aria-hidden="true">{{ secondsLeft }}</strong>
                    </span>
                    <span v-else-if="phase === 'closed'" class="lg-q__state">{{ t.closed_title }}</span>
                </div>

                <h2 class="lg-q__text">{{ question.text }}</h2>

                <div class="lg-opts" role="group" :aria-label="question.text">
                    <button
                        v-for="option in question.options"
                        :key="option.key"
                        type="button"
                        class="lg-opt"
                        :class="optionClass(option)"
                        :disabled="phase !== 'open' || !!myAnswer"
                        :aria-pressed="myAnswer === option.key ? 'true' : 'false'"
                        @click="answer(option)"
                    >
                        <span
                            v-if="option.pct !== null && phase !== 'open'"
                            class="lg-opt__bar"
                            :style="{ width: `${option.pct}%` }"
                            aria-hidden="true"
                        ></span>
                        <span class="lg-opt__key" aria-hidden="true">{{ option.key.toUpperCase() }}</span>
                        <span class="lg-opt__label">{{ option.label }}</span>
                        <span v-if="option.pct !== null && phase !== 'open'" class="lg-opt__pct">
                            <span class="lv-sr">{{ tr('votes_pct', { pct: option.pct }) }}</span>
                            <span aria-hidden="true">{{ option.pct }}%</span>
                        </span>
                        <span v-if="myAnswer === option.key" class="lg-opt__mine">
                            <svg viewBox="0 0 20 20" aria-hidden="true"><path d="M7.6 14.2 3.8 10.4l1.4-1.4 2.4 2.4 7.2-7.2 1.4 1.4z" fill="currentColor" /></svg>
                            <span class="lv-sr">{{ t.your_answer }}</span>
                        </span>
                    </button>
                </div>

                <p v-if="answerError" class="lg-msg lg-msg--error" role="alert">{{ answerError }}</p>
                <p v-else-if="phase === 'open'" class="lg-msg">{{ myAnswer ? t.answer_locked : t.tap_to_answer }}</p>
                <p v-else-if="phase === 'closed'" class="lg-msg">{{ myAnswer ? t.closed_text : t.missed }}</p>

                <div v-if="result" class="lg-result" :class="`lg-result--${result}`">
                    <template v-if="result === 'correct'">
                        <strong class="lg-result__title">{{ t.correct }}</strong>
                        <span class="lg-result__points">{{ tr('points_won', { points: shownPoints }) }}</span>
                    </template>
                    <template v-else>
                        <strong class="lg-result__title">{{ result === 'wrong' ? t.wrong : t.no_answer }}</strong>
                        <span v-if="correctLabel" class="lg-result__answer">{{ tr('correct_answer', { answer: correctLabel }) }}</span>
                    </template>
                </div>
            </div>
        </section>

        <!-- Top 10 desplegable -->
        <section v-if="state && state.leaderboard.length > 0" class="lg-board">
            <button type="button" class="lg-board__toggle" :aria-expanded="showBoard ? 'true' : 'false'" aria-controls="lg-board-list" @click="showBoard = !showBoard">
                <span>{{ showBoard ? t.hide_leaderboard : t.show_leaderboard }}</span>
                <span class="lg-board__count">{{ tr('participants', { count: numberFormat.format(state.participants) }) }}</span>
                <svg class="lg-board__chev" :class="{ 'is-open': showBoard }" viewBox="0 0 20 20" aria-hidden="true"><path d="M5 7.5 10 12.5 15 7.5" fill="none" stroke="currentColor" stroke-width="2" /></svg>
            </button>
            <ol v-show="showBoard" id="lg-board-list" class="lg-board__list">
                <li v-for="row in state.leaderboard" :key="`${row.rank}-${row.name}`" class="lg-board__row" :class="{ 'is-me': row.is_me }">
                    <span class="lg-board__rank">{{ row.rank }}</span>
                    <span class="lg-board__name">{{ row.name }}<small v-if="row.is_me"> · {{ t.you }}</small></span>
                    <span class="lg-board__pts">{{ numberFormat.format(row.points) }} <small>{{ t.pts }}</small></span>
                </li>
            </ol>
        </section>
    </div>
</template>
