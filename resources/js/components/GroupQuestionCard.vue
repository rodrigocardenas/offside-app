<script setup lang="ts">
import { computed, ref } from 'vue';

export interface QuestionVoter {
    user_id: number;
    name: string;
    avatar_url: string | null;
}

export interface QuestionOption {
    id: number;
    text: string;
    votes_pct: number;
    is_correct: boolean | null;
    // C8: solo con datos tras responder o con la pregunta cerrada; si no, [] y 0
    votes_count?: number;
    voters?: QuestionVoter[];
}

export interface TeamInfo {
    name: string;
    crest_url: string | null;
}

export interface Question {
    id: number;
    title: string;
    type: string;
    is_featured: boolean;
    points: number;
    available_until: string;
    closes_at: string;
    can_answer: boolean;
    is_disabled: boolean;
    status: 'open' | 'closed' | 'finished';
    match: null | { id: number; matchday: number | string | null; date: string; home: TeamInfo; away: TeamInfo };
    options: QuestionOption[];
    my_answer: null | { option_id: number; points_earned: number | null; is_correct: boolean | null };
}

export interface QuestionExtra {
    template_question_id?: number | null;
    liked?: boolean;
    disliked?: boolean;
    competition?: string | null;
}

export interface CardFeedback {
    kind: 'saving' | 'saved' | 'error' | 'session' | 'network';
    message: string;
}

const props = defineProps<{
    question: Question;
    extra: QuestionExtra | null;
    nowMs: number;
    pendingOptionId: number | null;
    feedback: CardFeedback | null;
    t: Record<string, string>;
    timezone: string;
    locale: string;
    defaultCrest: string;
    shareUrl: string | null;
    loginUrl: string;
    colors: { textSecondary: string; accentColor: string };
}>();

const emit = defineEmits<{
    (e: 'answer', optionId: number): void;
    (e: 'retry'): void;
}>();

const closesAtMs = computed(() => Date.parse(props.question.closes_at));

// El estado del servidor se corrige con el reloj local (ya ajustado con server_time):
// al llegar a closes_at la tarjeta pasa a cerrada sin recargar.
const effectiveStatus = computed<'open' | 'closed' | 'finished'>(() => {
    if (props.question.status === 'open' && Number.isFinite(closesAtMs.value) && closesAtMs.value <= props.nowMs) {
        return 'closed';
    }
    return props.question.status;
});

const isOpen = computed(() => effectiveStatus.value === 'open' && !props.question.is_disabled);
const canAnswer = computed(() => isOpen.value && props.question.can_answer && props.pendingOptionId === null);
const isSaving = computed(() => props.pendingOptionId !== null);
const myOptionId = computed(() => props.pendingOptionId ?? props.question.my_answer?.option_id ?? null);
const showPercentages = computed(() => props.question.my_answer !== null || effectiveStatus.value !== 'open');
const dimmed = computed(() => props.question.is_disabled || effectiveStatus.value !== 'open');

const sortedOptions = computed(() =>
    [...props.question.options].sort((a, b) => a.text.localeCompare(b.text, props.locale, { numeric: true }))
);

const titleId = computed(() => `gq-title-${props.question.id}`);

function trimName(name: string): string {
    return name.length > 20 ? name.slice(0, 20) : name;
}

const matchTime = computed(() => {
    if (!props.question.match?.date) {
        return '';
    }
    const date = new Date(props.question.match.date);
    try {
        return new Intl.DateTimeFormat(props.locale, {
            hour: '2-digit',
            minute: '2-digit',
            hour12: false,
            timeZone: props.timezone || undefined,
        }).format(date);
    } catch {
        return new Intl.DateTimeFormat(props.locale, { hour: '2-digit', minute: '2-digit', hour12: false }).format(date);
    }
});

const countdown = computed(() => {
    const left = closesAtMs.value - props.nowMs;
    if (!Number.isFinite(left) || left <= 0) {
        return props.t.time_up;
    }
    const days = Math.floor(left / 86400000);
    const hours = Math.floor((left % 86400000) / 3600000);
    const minutes = Math.floor((left % 3600000) / 60000);
    const seconds = Math.floor((left % 60000) / 1000);
    // Ultima hora: segundos visibles para que el cierre no "salte"
    if (days === 0 && hours === 0) {
        return `${minutes}m ${String(seconds).padStart(2, '0')}s`;
    }
    return `${days > 0 ? days + 'd ' : ''}${hours}h ${minutes}m`;
});

function optionState(option: QuestionOption): 'correct' | 'wrong' | 'selected' | 'idle' {
    if (effectiveStatus.value === 'finished') {
        if (option.is_correct) {
            return 'correct';
        }
        if (myOptionId.value === option.id) {
            return 'wrong';
        }
        return 'idle';
    }
    return myOptionId.value === option.id ? 'selected' : 'idle';
}

// C8: avatares de quien voto cada opcion (max 3 del backend) + "+N" con el resto
function optionVoters(option: QuestionOption): QuestionVoter[] {
    return showPercentages.value ? (option.voters ?? []).slice(0, 3) : [];
}

function extraVoters(option: QuestionOption): number {
    return Math.max(0, (option.votes_count ?? 0) - optionVoters(option).length);
}

function votersLabel(option: QuestionOption): string {
    const voters = optionVoters(option);
    if (voters.length === 0) {
        return '';
    }
    let label = (props.t.voted_by ?? ':names').replace(':names', voters.map((voter) => voter.name).join(', '));
    const extra = extraVoters(option);
    if (extra > 0) {
        label += ` ${(props.t.voters_more ?? '+:count').replace(':count', String(extra))}`;
    }
    return label;
}

function initials(name: string): string {
    const parts = name.trim().split(/\s+/).filter(Boolean);
    const letters = parts.length > 1 ? parts[0][0] + parts[parts.length - 1][0] : (parts[0] ?? '?').slice(0, 2);
    return letters.toUpperCase();
}

// Avatares cuya imagen fallo al cargar: se pintan con iniciales
const brokenAvatars = ref(new Set<string>());

function avatarKey(option: QuestionOption, voter: QuestionVoter): string {
    return `${option.id}-${voter.user_id}`;
}

function onAvatarError(option: QuestionOption, voter: QuestionVoter) {
    brokenAvatars.value = new Set(brokenAvatars.value).add(avatarKey(option, voter));
}

function optionLabel(option: QuestionOption): string {
    const parts = [option.text];
    if (showPercentages.value) {
        parts.push(props.t.votes_pct.replace(':pct', String(option.votes_pct)));
        const voters = votersLabel(option);
        if (voters) {
            parts.push(voters);
        }
    }
    const state = optionState(option);
    if (state === 'correct') {
        parts.push(props.t.correct_answer);
    } else if (state === 'selected' || state === 'wrong') {
        parts.push(props.t.your_answer);
    }
    return parts.join(', ');
}

function select(option: QuestionOption) {
    if (!canAnswer.value || myOptionId.value === option.id) {
        return;
    }
    emit('answer', option.id);
}

function reloadPage() {
    window.location.reload();
}

function onCrestError(event: Event) {
    const img = event.target as HTMLImageElement;
    if (img.src !== props.defaultCrest) {
        img.src = props.defaultCrest;
    }
}
</script>

<template>
    <article
        :id="`question${question.id}`"
        class="gq-card"
        :class="{ 'gq-card--featured': question.is_featured, 'gq-card--dim': dimmed }"
        :aria-labelledby="titleId"
        :aria-busy="isSaving ? 'true' : 'false'"
    >
        <span :id="`question-${question.id}`" class="question-anchor" aria-hidden="true"></span>

        <header class="gq-card__header">
            <span class="gq-card__badge">
                <template v-if="question.is_featured">⭐ </template>{{ t.prediction_of_the_day }}
            </span>
            <p class="gq-card__meta">
                <i class="fas fa-circle gq-card__dot" aria-hidden="true"></i>
                <template v-if="extra?.competition">{{ extra.competition }} • </template>
                {{ t.matchday }} {{ question.match?.matchday ?? 'TBD' }}
                <span class="gq-card__points" :class="{ 'gq-card__points--featured': question.is_featured }">• {{ question.points }} {{ t.points_suffix }}</span>
            </p>
        </header>

        <div v-if="question.match" class="gq-card__match">
            <div class="gq-card__team">
                <img
                    :src="question.match.home.crest_url || defaultCrest"
                    :alt="question.match.home.name"
                    :title="question.match.home.name"
                    width="64"
                    height="64"
                    loading="lazy"
                    @error="onCrestError"
                >
                <span>{{ trimName(question.match.home.name) }}</span>
            </div>
            <span class="gq-card__time">{{ matchTime }}</span>
            <div class="gq-card__team">
                <img
                    :src="question.match.away.crest_url || defaultCrest"
                    :alt="question.match.away.name"
                    :title="question.match.away.name"
                    width="64"
                    height="64"
                    loading="lazy"
                    @error="onCrestError"
                >
                <span>{{ trimName(question.match.away.name) }}</span>
            </div>
        </div>

        <h3 :id="titleId" class="gq-card__title">{{ question.title }}</h3>

        <div class="gq-card__options" role="radiogroup" :aria-labelledby="titleId" :aria-disabled="canAnswer ? 'false' : 'true'">
            <button
                v-for="option in sortedOptions"
                :key="option.id"
                type="button"
                role="radio"
                class="gq-option"
                :class="[`gq-option--${optionState(option)}`, { 'gq-option--interactive': canAnswer, 'gq-option--pending': pendingOptionId === option.id }]"
                :aria-checked="myOptionId === option.id ? 'true' : 'false'"
                :aria-disabled="canAnswer ? 'false' : 'true'"
                :aria-label="optionLabel(option)"
                @click="select(option)"
            >
                <span class="gq-option__text">{{ option.text }}</span>
                <span
                    v-if="optionVoters(option).length > 0"
                    class="gq-option__voters"
                    :title="votersLabel(option)"
                    aria-hidden="true"
                >
                    <span v-for="voter in optionVoters(option)" :key="voter.user_id" class="gq-voter">
                        <img
                            v-if="voter.avatar_url && !brokenAvatars.has(avatarKey(option, voter))"
                            :src="voter.avatar_url"
                            alt=""
                            class="gq-voter__img"
                            loading="lazy"
                            @error="onAvatarError(option, voter)"
                        >
                        <template v-else>{{ initials(voter.name) }}</template>
                    </span>
                    <span v-if="extraVoters(option) > 0" class="gq-voter gq-voter--more">+{{ extraVoters(option) }}</span>
                </span>
                <span v-if="pendingOptionId === option.id" class="gq-option__spinner" aria-hidden="true"></span>
                <span v-else-if="showPercentages" class="gq-option__pct" aria-hidden="true">{{ option.votes_pct }}%</span>
                <span
                    v-if="showPercentages"
                    class="gq-option__bar"
                    :style="{ width: `${Math.max(0, Math.min(100, option.votes_pct))}%` }"
                    aria-hidden="true"
                ></span>
            </button>
        </div>

        <p class="gq-card__timer">
            <i class="fas fa-clock" aria-hidden="true"></i>
            <template v-if="question.is_disabled">{{ t.question_disabled }}</template>
            <template v-else-if="effectiveStatus === 'finished'">{{ t.match_finished }}</template>
            <template v-else-if="effectiveStatus === 'closed'">{{ t.closed }}</template>
            <template v-else>
                {{ t.closes_in }}
                <time :datetime="question.closes_at">{{ countdown }}</time>
            </template>
        </p>

        <!-- Estado del guardado / errores (tambien se anuncia en la region aria-live del carrusel) -->
        <div v-if="feedback" class="gq-card__feedback" :class="`gq-card__feedback--${feedback.kind}`">
            <span>{{ feedback.message }}</span>
            <template v-if="feedback.kind === 'session'">
                <button type="button" class="gq-card__feedback-action" @click="reloadPage">{{ t.reload }}</button>
                <a class="gq-card__feedback-action" :href="loginUrl">{{ t.login }}</a>
            </template>
            <button v-else-if="feedback.kind === 'network'" type="button" class="gq-card__feedback-action" @click="emit('retry')">{{ t.retry }}</button>
        </div>

        <footer class="gq-card__footer">
            <a
                v-if="shareUrl && question.my_answer"
                :href="shareUrl"
                class="gq-card__share"
                :title="t.share"
                :aria-label="t.share"
            >
                <i class="fas fa-share-alt" aria-hidden="true"></i>
            </a>
            <span v-else></span>

            <!-- Reacciones: las gestiona el handler delegado de groups/show (.like-btn / .dislike-btn) -->
            <div v-if="extra?.template_question_id" class="gq-card__reactions">
                <button
                    type="button"
                    class="like-btn"
                    :data-question-id="question.id"
                    :data-template-question-id="extra.template_question_id"
                    :data-default-color="colors.textSecondary"
                    :data-active-color="colors.accentColor"
                    :style="{ color: extra.liked ? colors.accentColor : colors.textSecondary }"
                    :aria-label="t.like"
                    :title="t.like"
                >
                    <i class="fas fa-thumbs-up" aria-hidden="true"></i>
                </button>
                <button
                    type="button"
                    class="dislike-btn"
                    :data-question-id="question.id"
                    :data-template-question-id="extra.template_question_id"
                    :data-default-color="colors.textSecondary"
                    data-active-color="#ef4444"
                    :style="{ color: extra.disliked ? '#ef4444' : colors.textSecondary }"
                    :aria-label="t.dislike"
                    :title="t.dislike"
                >
                    <i class="fas fa-thumbs-down" aria-hidden="true"></i>
                </button>
            </div>
        </footer>
    </article>
</template>
