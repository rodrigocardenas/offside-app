<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import qrcode from 'qrcode-generator';

/*
 * Overlay del stream (contrato C15, T86): lienzo vertical 1080x1920 escalado a la ventana
 * (fuente de navegador en TikTok Live Studio / OBS). Fondo transparente o croma (?bg=green).
 * Sondea overlay/state cada segundo (una sola instancia; el state del servidor se cachea 1 s).
 * QR generado en el cliente hacia join_url. Sin textos de premios (Enmienda 1).
 */

type Option = { key: string; label: string; pct: number | null };
type Question = { id: number; position: number; text: string; options: Option[]; status: 'open' | 'closed' | 'revealed'; opened_at: string; closes_at: string; correct_key: string | null };
type State = {
    session: { code: string; title: string; status: 'draft' | 'live' | 'ended' };
    question: Question | null;
    leaderboard: { rank: number; name: string; points: number }[];
    participants: number;
    join_url?: string;
    server_time: string;
};

const props = defineProps<{
    stateUrl: string;
    joinUrl: string;
    background: 'transparent' | 'green';
    locale: string;
    i18n: Record<string, string>;
}>();

const t = new Proxy(props.i18n, { get: (target, key: string) => target[key] ?? key });
const tr = (key: string, params: Record<string, string | number>) =>
    Object.entries(params).reduce((text, [name, value]) => text.replace(`:${name}`, String(value)), t[key]);

const WIDTH = 1080;
const HEIGHT = 1920;

const state = ref<State | null>(null);
const offline = ref(false);
const scale = ref(1);
const clockOffset = ref(0);
const nowMs = ref(Date.now());
let pollTimer: number | undefined;
let tickTimer: number | undefined;
let delay = 1000;
let stopped = false;

const numberFormat = new Intl.NumberFormat(props.locale || 'es');

const joinUrl = computed(() => state.value?.join_url || props.joinUrl);
const joinLabel = computed(() => joinUrl.value.replace(/^https?:\/\//, '').replace(/\/$/, ''));
const question = computed(() => (state.value?.session.status === 'live' ? state.value.question : null));
const remainingMs = computed(() => (question.value ? new Date(question.value.closes_at).getTime() - (nowMs.value + clockOffset.value) : 0));
const totalMs = computed(() => (question.value ? new Date(question.value.closes_at).getTime() - new Date(question.value.opened_at).getTime() : 1));
const secondsLeft = computed(() => Math.max(0, Math.ceil(remainingMs.value / 1000)));
const isOpen = computed(() => question.value?.status === 'open' && remainingMs.value > 0);
const progress = computed(() => Math.min(1, Math.max(0, remainingMs.value / Math.max(1, totalMs.value))));
const ended = computed(() => state.value?.session.status === 'ended');
// QR grande cuando no hay pregunta en pantalla
const qrBig = computed(() => !question.value && !ended.value);
const showBoard = computed(() => !isOpen.value && (state.value?.leaderboard.length ?? 0) > 0);

// QR como un unico <path> (sin v-html)
const qr = computed(() => {
    const code = qrcode(0, 'M');
    code.addData(joinUrl.value);
    code.make();
    const count = code.getModuleCount();
    let path = '';
    for (let row = 0; row < count; row++) {
        for (let col = 0; col < count; col++) {
            if (code.isDark(row, col)) {
                path += `M${col} ${row}h1v1h-1z`;
            }
        }
    }
    return { size: count, path };
});

function fit() {
    scale.value = Math.min(window.innerWidth / WIDTH, window.innerHeight / HEIGHT);
}

async function poll() {
    if (stopped) {
        return;
    }
    try {
        const response = await fetch(props.stateUrl, { headers: { Accept: 'application/json' }, cache: 'no-store' });
        if (!response.ok) {
            throw new Error(`HTTP ${response.status}`);
        }
        const body: State = await response.json();
        const server = new Date(body.server_time).getTime();
        if (!Number.isNaN(server)) {
            clockOffset.value = server - Date.now();
        }
        state.value = body;
        offline.value = false;
        delay = 1000;
    } catch {
        offline.value = true;
        delay = Math.min(10000, delay * 2);
    } finally {
        pollTimer = window.setTimeout(poll, delay);
    }
}

function optionClass(option: Option) {
    const q = question.value;
    return {
        'is-correct': q?.status === 'revealed' && q.correct_key === option.key,
        'is-dim': q?.status === 'revealed' && q.correct_key !== option.key,
    };
}

onMounted(() => {
    fit();
    window.addEventListener('resize', fit);
    tickTimer = window.setInterval(() => (nowMs.value = Date.now()), 200);
    poll();
});

onBeforeUnmount(() => {
    stopped = true;
    window.clearTimeout(pollTimer);
    window.clearInterval(tickTimer);
    window.removeEventListener('resize', fit);
});
</script>

<template>
    <div class="lo-viewport" :class="`lo-viewport--${background}`">
        <div class="lo" :style="{ transform: `scale(${scale})` }">
            <!-- Cabecera -->
            <header class="lo-head">
                <span class="lo-pill"><span class="lo-dot" aria-hidden="true"></span>{{ t.live_badge }}</span>
                <span class="lo-pill lo-pill--brand">{{ t.handle }}</span>
                <span v-if="state && state.participants > 0" class="lo-pill">{{ tr('participants', { count: numberFormat.format(state.participants) }) }}</span>
                <span v-if="offline" class="lo-offline" aria-hidden="true"></span>
            </header>

            <!-- QR -->
            <div class="lo-qr" :class="{ 'lo-qr--big': qrBig, 'lo-qr--ended': ended }">
                <svg class="lo-qr__code" :viewBox="`-2 -2 ${qr.size + 4} ${qr.size + 4}`" shape-rendering="crispEdges" role="img" :aria-label="joinUrl">
                    <rect x="-2" y="-2" :width="qr.size + 4" :height="qr.size + 4" fill="#fff" />
                    <path :d="qr.path" fill="#0a2e2c" />
                </svg>
                <div class="lo-qr__text">
                    <strong>{{ t.overlay_scan }}</strong>
                    <span>{{ joinLabel }}</span>
                </div>
            </div>

            <!-- Espera -->
            <p v-if="qrBig" class="lo-waiting">{{ state?.session.status === 'live' ? t.overlay_waiting : state?.session.title }}</p>

            <!-- Ranking -->
            <section v-if="showBoard" class="lo-board" :class="{ 'lo-board--ended': ended, 'lo-board--side': !!question }">
                <h2 class="lo-board__title">{{ ended ? t.overlay_ended : t.leaderboard }}</h2>
                <TransitionGroup tag="ol" name="lo-row" class="lo-board__list">
                    <li v-for="row in state!.leaderboard" :key="row.name" class="lo-board__row" :class="`lo-board__row--${row.rank}`">
                        <span class="lo-board__rank">{{ row.rank }}</span>
                        <span class="lo-board__name">{{ row.name }}</span>
                        <span class="lo-board__pts">{{ numberFormat.format(row.points) }}</span>
                    </li>
                </TransitionGroup>
            </section>

            <!-- Pregunta -->
            <Transition name="lo-q">
                <section v-if="question" :key="question.id" class="lo-q">
                    <div class="lo-q__top">
                        <span class="lo-q__n">{{ tr('question_n', { n: question.position }) }}</span>
                        <span v-if="isOpen" class="lo-q__timer">
                            <svg viewBox="0 0 36 36" aria-hidden="true">
                                <circle cx="18" cy="18" r="15.5" class="lo-q__ring-bg" />
                                <circle cx="18" cy="18" r="15.5" class="lo-q__ring" :class="{ 'is-low': secondsLeft <= 5 }" :style="{ strokeDashoffset: String(97.4 * (1 - progress)) }" />
                            </svg>
                            <strong>{{ secondsLeft }}</strong>
                        </span>
                        <span v-else class="lo-q__state">{{ question.status === 'revealed' ? t.overlay_correct : t.time_up }}</span>
                    </div>
                    <h2 class="lo-q__text">{{ question.text }}</h2>
                    <ul class="lo-opts">
                        <li v-for="option in question.options" :key="option.key" class="lo-opt" :class="optionClass(option)">
                            <span class="lo-opt__bar" :style="{ width: `${option.pct ?? 0}%` }"></span>
                            <span class="lo-opt__key">{{ option.key.toUpperCase() }}</span>
                            <span class="lo-opt__label">{{ option.label }}</span>
                            <span class="lo-opt__pct">{{ option.pct ?? 0 }}%</span>
                        </li>
                    </ul>
                </section>
            </Transition>
        </div>
    </div>
</template>
