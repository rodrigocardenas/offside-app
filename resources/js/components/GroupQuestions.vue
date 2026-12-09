<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref } from 'vue';
import GroupQuestionCard from './GroupQuestionCard.vue';
import type { CardFeedback, Question, QuestionExtra } from './GroupQuestionCard.vue';

const props = defineProps<{
    questionsUrl: string;
    answerUrlTemplate: string;
    csrfToken: string;
    isDark: boolean;
    timezone: string;
    locale: string;
    defaultCrest: string;
    loginUrl: string;
    shareUrlTemplate: string | null;
    extras: Record<string, QuestionExtra>;
    i18n: Record<string, string>;
    theme: Record<string, string>;
    backgroundUrl?: string;
    extraSlide: HTMLElement | null;
    onReady: () => void;
    onFallback?: () => void;
}>();

const t = props.i18n;
const questions = ref<Question[]>([]);
const loaded = ref(false);
const nowMs = ref(Date.now());
const clockOffset = ref(0); // server_time - reloj del dispositivo
const pending = ref<Record<number, number | null>>({});
const feedback = ref<Record<number, CardFeedback | null>>({});
const liveMessage = ref('');
const activeIndex = ref(0);
const track = ref<HTMLElement | null>(null);
const extraSlot = ref<HTMLElement | null>(null);
const lastAttempt = ref<Record<number, number>>({});

const reduceMotion = typeof window !== 'undefined'
    && window.matchMedia
    && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

let ticker: number | undefined;
let feedbackTimers: Record<number, number> = {};

// Destacadas primero (el servidor ya las ordena; sort estable para no depender de ello)
const orderedQuestions = computed(() => {
    return questions.value
        .map((question, index) => ({ question, index }))
        .sort((a, b) => Number(b.question.is_featured) - Number(a.question.is_featured) || a.index - b.index)
        .map(({ question }) => question);
});

const slideCount = computed(() => orderedQuestions.value.length + (props.extraSlide ? 1 : 0));

const themeStyle = computed(() => ({
    '--gq-card-bg': props.theme.componentsBackground,
    '--gq-option-bg': props.theme.bgSecondary,
    '--gq-option-hover': props.theme.buttonBgHover,
    '--gq-nav-bg': props.theme.bgTertiary,
    '--gq-text': props.theme.textPrimary,
    '--gq-text-secondary': props.theme.textSecondary,
    '--gq-border': props.theme.borderColor,
    '--gq-accent': props.theme.accentColor,
    '--gq-accent-dark': props.theme.accentDark,
    // T43: mismo fondo que el hero del grupo
    ...(props.backgroundUrl ? { '--gq-bg-image': `url('${props.backgroundUrl.replace(/'/g, "%27")}')` } : {}),
}));

function syncClock(serverTime: string | undefined) {
    const serverMs = serverTime ? Date.parse(serverTime) : NaN;
    if (Number.isFinite(serverMs)) {
        clockOffset.value = serverMs - Date.now();
    }
    nowMs.value = Date.now() + clockOffset.value;
}

function shareUrlFor(question: Question): string | null {
    if (!props.shareUrlTemplate || !question.match) {
        return null;
    }
    return props.shareUrlTemplate.replace('__MATCH__', String(question.match.id));
}

function announce(message: string) {
    // Vaciar y volver a poner para que los lectores de pantalla lo repitan aunque el texto coincida
    liveMessage.value = '';
    nextTick(() => {
        liveMessage.value = message;
    });
}

function setFeedback(questionId: number, value: CardFeedback | null, autoClearMs = 0) {
    window.clearTimeout(feedbackTimers[questionId]);
    feedback.value = { ...feedback.value, [questionId]: value };
    if (value) {
        announce(value.message);
    }
    if (value && autoClearMs > 0) {
        feedbackTimers[questionId] = window.setTimeout(() => {
            feedback.value = { ...feedback.value, [questionId]: null };
        }, autoClearMs);
    }
}

function replaceQuestion(updated: Question) {
    questions.value = questions.value.map((question) => (question.id === updated.id ? updated : question));
}

async function fetchQuestions(): Promise<boolean> {
    const response = await fetch(props.questionsUrl, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
        credentials: 'same-origin',
    });
    if (!response.ok) {
        throw new Error(`GET ${response.status}`);
    }
    const data = await response.json();
    syncClock(data.server_time);
    questions.value = Array.isArray(data.questions) ? data.questions : [];
    return true;
}

function errorMessageFor(code: string | undefined, serverMessage: string | undefined): string {
    const byCode: Record<string, string> = {
        question_closed: t.error_question_closed,
        already_answered: t.error_already_answered,
        not_member: t.error_not_member,
        invalid_option: t.error_invalid_option,
    };
    return serverMessage || (code && byCode[code]) || t.error_generic;
}

async function answer(question: Question, optionId: number) {
    if (pending.value[question.id]) {
        return;
    }

    // Estado optimista: marcamos la opcion y mostramos "guardando"; si falla, rollback
    const snapshot: Question = JSON.parse(JSON.stringify(question));
    lastAttempt.value = { ...lastAttempt.value, [question.id]: optionId };
    pending.value = { ...pending.value, [question.id]: optionId };
    setFeedback(question.id, { kind: 'saving', message: t.saving });

    const url = props.answerUrlTemplate.replace('{id}', String(question.id));

    let response: Response;
    try {
        response = await fetch(url, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                'X-CSRF-TOKEN': props.csrfToken,
            },
            body: JSON.stringify({ question_option_id: optionId }),
        });
    } catch {
        pending.value = { ...pending.value, [question.id]: null };
        replaceQuestion(snapshot);
        setFeedback(question.id, { kind: 'network', message: t.error_network });
        window.showErrorToast?.(t.error_network);
        return;
    }

    let data: any = null;
    try {
        data = await response.json();
    } catch {
        data = null;
    }

    pending.value = { ...pending.value, [question.id]: null };

    if (response.ok && data?.question) {
        replaceQuestion(data.question);
        setFeedback(question.id, { kind: 'saved', message: t.saved }, 2500);
        return;
    }

    replaceQuestion(snapshot);

    if (response.status === 401 || response.status === 419) {
        setFeedback(question.id, { kind: 'session', message: t.error_session_expired });
        window.showErrorToast?.(t.error_session_expired);
        return;
    }

    // 422 de validacion de Laravel llega como {message, errors}: se trata como opcion invalida
    const code: string | undefined = data?.error ?? (response.status === 422 ? 'invalid_option' : undefined);
    const message = errorMessageFor(code, data?.error ? data?.message : undefined);
    setFeedback(question.id, { kind: 'error', message }, 6000);
    window.showErrorToast?.(message);

    if (code === 'question_closed') {
        replaceQuestion({ ...snapshot, status: snapshot.status === 'finished' ? 'finished' : 'closed', can_answer: false });
    } else if (code === 'already_answered') {
        // Traemos la respuesta real guardada
        fetchQuestions().catch(() => undefined);
    }
}

function retry(question: Question) {
    const optionId = lastAttempt.value[question.id];
    if (optionId) {
        answer(question, optionId);
    }
}

function slides(): HTMLElement[] {
    return track.value ? (Array.from(track.value.children) as HTMLElement[]) : [];
}

function updateActive() {
    const container = track.value;
    if (!container) {
        return;
    }
    let best = 0;
    let bestDistance = Infinity;
    slides().forEach((slide, index) => {
        const distance = Math.abs(slide.offsetLeft - container.offsetLeft - container.scrollLeft);
        if (distance < bestDistance) {
            bestDistance = distance;
            best = index;
        }
    });
    activeIndex.value = best;
}

function goTo(index: number) {
    const container = track.value;
    const slide = slides()[index];
    if (!container || !slide) {
        return;
    }
    container.scrollTo({ left: slide.offsetLeft - container.offsetLeft, behavior: reduceMotion ? 'auto' : 'smooth' });
}

function step(direction: number) {
    goTo(Math.max(0, Math.min(slideCount.value - 1, activeIndex.value + direction)));
}

let scrollFrame = 0;
function onScroll() {
    if (scrollFrame) {
        return;
    }
    scrollFrame = window.requestAnimationFrame(() => {
        scrollFrame = 0;
        updateActive();
    });
}

function focusHashQuestion() {
    const match = window.location.hash.match(/^#question-?(\d+)$/);
    if (!match) {
        return;
    }
    const index = orderedQuestions.value.findIndex((question) => question.id === Number(match[1]));
    if (index >= 0) {
        goTo(index);
    }
}

onMounted(async () => {
    try {
        await fetchQuestions();
    } catch (error) {
        // Sin datos: se queda el carrusel Blade (fallback), que sigue funcionando con su formulario
        console.error('No se pudieron cargar las predicciones del grupo:', error);
        props.onFallback?.();
        return;
    }

    loaded.value = true;
    await nextTick();

    // La slide social / de invitacion sigue siendo Blade: se mueve tal cual al carrusel Vue
    if (props.extraSlide && extraSlot.value) {
        extraSlot.value.appendChild(props.extraSlide);
    }

    props.onReady();
    updateActive();
    focusHashQuestion();

    ticker = window.setInterval(() => {
        nowMs.value = Date.now() + clockOffset.value;
    }, 1000);
    window.addEventListener('resize', updateActive);
});

onBeforeUnmount(() => {
    window.clearInterval(ticker);
    window.removeEventListener('resize', updateActive);
    Object.values(feedbackTimers).forEach((timer) => window.clearTimeout(timer));
    feedbackTimers = {};
});

declare global {
    interface Window {
        showErrorToast?: (message: string, duration?: number) => void;
    }
}
</script>

<template>
    <section
        v-show="loaded"
        class="gq mt-1"
        :class="{ 'gq--dark': isDark, 'gq--image': !!backgroundUrl }"
        :style="themeStyle"
        aria-roledescription="carousel"
        :aria-label="t.carousel_label"
    >
        <p class="gq__live" aria-live="polite" role="status">{{ liveMessage }}</p>

        <div v-if="orderedQuestions.length === 0 && !extraSlide" class="questions-empty" :class="{ 'questions-empty--dark': isDark }">
            <span class="questions-empty__icon" aria-hidden="true"><i class="fas fa-inbox"></i></span>
            <p class="questions-empty__text">{{ t.no_questions }}</p>
        </div>

        <div v-else class="gq__viewport">
            <div ref="track" class="gq__track" @scroll.passive="onScroll">
                <div
                    v-for="(question, index) in orderedQuestions"
                    :key="question.id"
                    class="gq__slide"
                    role="group"
                    aria-roledescription="slide"
                    :aria-label="t.slide_label.replace(':current', String(index + 1)).replace(':total', String(slideCount))"
                >
                    <GroupQuestionCard
                        :question="question"
                        :extra="extras[String(question.id)] ?? null"
                        :now-ms="nowMs"
                        :pending-option-id="pending[question.id] ?? null"
                        :feedback="feedback[question.id] ?? null"
                        :t="t"
                        :timezone="timezone"
                        :locale="locale"
                        :default-crest="defaultCrest"
                        :share-url="shareUrlFor(question)"
                        :login-url="loginUrl"
                        :colors="{ textSecondary: theme.textSecondary, accentColor: theme.accentColor }"
                        @answer="(optionId: number) => answer(question, optionId)"
                        @retry="retry(question)"
                    />
                </div>
                <div v-if="extraSlide" ref="extraSlot" class="gq__slide gq__slide--extra"></div>
            </div>

            <template v-if="slideCount > 1">
                <button type="button" class="gq__arrow gq__arrow--prev" :aria-label="t.previous" :disabled="activeIndex === 0" @click="step(-1)">
                    <i class="fas fa-chevron-left" aria-hidden="true"></i>
                </button>
                <button type="button" class="gq__arrow gq__arrow--next" :aria-label="t.next" :disabled="activeIndex >= slideCount - 1" @click="step(1)">
                    <i class="fas fa-chevron-right" aria-hidden="true"></i>
                </button>
            </template>
        </div>

        <div v-if="slideCount > 1" class="gq__dots">
            <button
                v-for="index in slideCount"
                :key="index"
                type="button"
                class="gq__dot"
                :class="{ 'is-active': activeIndex === index - 1 }"
                :aria-label="t.go_to_slide.replace(':n', String(index))"
                :aria-current="activeIndex === index - 1 ? 'true' : undefined"
                @click="goTo(index - 1)"
            ></button>
        </div>
    </section>
</template>
