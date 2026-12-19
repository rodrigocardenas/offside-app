<script setup lang="ts">
import { http, HttpError } from '../shell/http';
import { computed, onMounted, ref } from 'vue';
import PreMatchHowTo from './PreMatchHowTo.vue';
import { usePreMatchCover } from './usePreMatchCover';

/*
 * Lista de Pre Match del grupo (contrato C9). Isla Vue sobre GET /groups/{group}/pre-matches/data.
 * La lista Blade de la pagina es el fallback: se oculta mientras carga, se retira con la primera respuesta valida
 * (onReady) y vuelve a mostrarse si la carga falla por red o error del servidor (onFallback).
 */

interface Person {
    user_id: number;
    name: string;
    avatar_url: string | null;
}

interface Team {
    name: string;
    crest_url: string | null;
}

type PreMatchStatus = 'pending' | 'active' | 'completed' | 'cancelled';

interface PreMatchItem {
    id: number;
    status: PreMatchStatus;
    url: string;
    match: {
        id: number;
        date: string | null;
        status: string;
        home: Team;
        away: Team;
        score: null | { home: number; away: number };
    };
    penalty: { type: 'POINTS' | 'SOCIAL'; points: number | null; description: string | null };
    creator: Person | null;
    propositions_count: number;
    approved_count: number;
    participants: Person[];
    participants_count: number;
    my_status: 'none' | 'proposed' | 'voted';
    is_participant?: boolean;
    can_join?: boolean;
    created_at: string;
}

interface Penalty {
    id: number;
    user: Person;
    type: 'POINTS' | 'SOCIAL';
    points: number | null;
    description: string | null;
    fulfilled: boolean;
    can_mark_paid?: boolean;
    pre_match_id: number;
    created_at: string;
}

interface PreMatchResponse {
    group: { id: number; name: string; is_public: boolean };
    can_create: boolean;
    counts: { pending: number; active: number; completed: number };
    pre_matches: PreMatchItem[];
    penalties: Penalty[];
}

type ErrorKind = 'session' | 'forbidden' | 'network' | 'generic';
type Filter = 'active' | 'pending' | 'completed' | 'all';

const props = defineProps<{
    endpoint: string;
    loginUrl: string;
    groupId: number;
    groupUrl: string;
    isDark: boolean;
    locale: string;
    i18n: Record<string, string>;
    howtoI18n: Record<string, string>;
    coverUrl?: string;
    onReady?: () => void;
    onFallback?: (show: boolean) => void;
}>();

const t = new Proxy(props.i18n, {
    get: (target, key: string) => target[key] ?? key,
});

// T75: portada del grupo como fondo de la cabecera (con scrim); si no carga, degradado de siempre
const { coverReady, coverStyle } = usePreMatchCover(() => props.coverUrl);

const HOWTO_KEY = 'offside.prematch.howto.seen';
const PENALTIES_PREVIEW = 3;

const status = ref<'loading' | 'ready' | 'error'>('loading');
const errorKind = ref<ErrorKind | null>(null);
const errorMessage = ref('');
const data = ref<PreMatchResponse | null>(null);
const filter = ref<Filter>('all');
const showAllPenalties = ref(false);
const howToOpen = ref(false);
const brokenImages = ref(new Set<string>());

const counts = computed(() => data.value?.counts ?? { pending: 0, active: 0, completed: 0 });
const totalCount = computed(() => data.value?.pre_matches.length ?? 0);

const filters = computed<{ key: Filter; label: string; count: number }[]>(() => [
    { key: 'all', label: t.filter_all, count: totalCount.value },
    { key: 'active', label: t.filter_active, count: counts.value.active },
    { key: 'pending', label: t.filter_pending, count: counts.value.pending },
    { key: 'completed', label: t.filter_completed, count: counts.value.completed },
]);

const visibleItems = computed(() => {
    const items = data.value?.pre_matches ?? [];
    return filter.value === 'all' ? items : items.filter((item) => item.status === filter.value);
});

const penalties = computed(() => data.value?.penalties ?? []);
const visiblePenalties = computed(() => (showAllPenalties.value ? penalties.value : penalties.value.slice(0, PENALTIES_PREVIEW)));

const emptyText = computed(() => {
    if (totalCount.value === 0) {
        return data.value?.can_create ? t.empty_can_create : t.empty;
    }
    return t[`empty_${filter.value}`];
});

async function request(): Promise<PreMatchResponse> {
    return http<PreMatchResponse>(props.endpoint);
}

function describeError(error: unknown): { kind: ErrorKind; message: string } {
    const code = error instanceof HttpError ? error.status : 0;
    if (code === 401 || code === 419) {
        return { kind: 'session', message: t.error_session_expired };
    }
    if (code === 403) {
        return { kind: 'forbidden', message: (error as HttpError).serverMessage || t.error_forbidden };
    }
    if (code === 0) {
        return { kind: 'network', message: t.error_network };
    }
    return { kind: 'generic', message: t.error_generic };
}

async function load() {
    status.value = 'loading';
    errorKind.value = null;
    props.onFallback?.(false);
    try {
        data.value = await request();
        status.value = 'ready';
        props.onReady?.();
    } catch (error) {
        const described = describeError(error);
        status.value = 'error';
        errorKind.value = described.kind;
        errorMessage.value = described.message;
        props.onFallback?.(described.kind === 'network' || described.kind === 'generic');
        if (described.kind === 'session') {
            window.showErrorToast?.(described.message);
        }
    }
}


// ---------- Marcar penitencia como pagada (C20) ----------
const payConfirmId = ref<number | null>(null);
const payPending = ref<Record<number, boolean>>({});
const payError = ref('');

function payErrorMessage(error: unknown): string {
    if (error instanceof HttpError) {
        if (error.status === 401 || error.status === 419) return t.error_session_expired;
        if (error.status === 0) return t.error_network;
        if (error.status === 403) return t.pay_error_forbidden;
        if (error.status === 422) return t.pay_error_already_paid;
    }
    return t.pay_error_generic;
}

async function markPaid(penalty: Penalty) {
    if (payPending.value[penalty.id]) {
        return;
    }
    const previous = { fulfilled: penalty.fulfilled, can_mark_paid: penalty.can_mark_paid };
    // Optimista
    penalty.fulfilled = true;
    penalty.can_mark_paid = false;
    payConfirmId.value = null;
    payError.value = '';
    payPending.value = { ...payPending.value, [penalty.id]: true };
    try {
        await http(`/api/group-penalties/${penalty.id}/paid`, { method: 'PATCH' });
        window.showSuccessToast?.(t.pay_done);
    } catch (error) {
        if (error instanceof HttpError && error.status === 422) {
            // Ya estaba pagada: se queda como pagada
            payError.value = t.pay_error_already_paid;
            return;
        }
        penalty.fulfilled = previous.fulfilled;
        penalty.can_mark_paid = previous.can_mark_paid;
        payError.value = payErrorMessage(error);
        window.showErrorToast?.(payError.value);
    } finally {
        payPending.value = { ...payPending.value, [penalty.id]: false };
    }
}

function reloadPage() {
    window.location.reload();
}

function openCreate() {
    window.openCreatePreMatchModal?.(props.groupId);
}

function openHowTo() {
    howToOpen.value = true;
}

function closeHowTo() {
    howToOpen.value = false;
    try {
        window.localStorage.setItem(HOWTO_KEY, '1');
    } catch {
        // Sin localStorage (modo privado): se volvera a mostrar la proxima vez
    }
}

function initials(name: string): string {
    return (
        name
            .split(/\s+/)
            .filter(Boolean)
            .slice(0, 2)
            .map((part) => part[0]?.toUpperCase() ?? '')
            .join('') || '?'
    );
}

function imageOk(key: string, url: string | null): boolean {
    return !!url && !brokenImages.value.has(key);
}

function markBroken(key: string) {
    brokenImages.value = new Set(brokenImages.value).add(key);
}

function formatDate(iso: string | null): string {
    if (!iso) {
        return t.date_tbd;
    }
    try {
        return new Intl.DateTimeFormat(props.locale, {
            weekday: 'short',
            day: 'numeric',
            month: 'short',
            hour: '2-digit',
            minute: '2-digit',
        }).format(new Date(iso));
    } catch {
        return iso;
    }
}

function statusLabel(item: PreMatchItem): string {
    return t[`status_${item.status}`];
}

function penaltyLabel(penalty: { type: string; points: number | null; description: string | null }): string {
    if (penalty.type === 'POINTS') {
        return t.penalty_points.replace(':points', String(penalty.points ?? 0));
    }
    return penalty.description || t.penalty_social;
}

// CTA segun estado y lo que ya hizo el usuario (C9 my_status)
function cta(item: PreMatchItem): { label: string; kind: 'primary' | 'vote' | 'ghost' | 'result' } {
    if (item.status === 'pending') {
        if (item.can_join && item.is_participant === false) {
            return { label: t.cta_join, kind: 'primary' };
        }
        if (item.is_participant === false) {
            return { label: t.cta_view, kind: 'ghost' };
        }
        if (item.my_status === 'none') {
            return { label: t.cta_propose, kind: 'primary' };
        }
        if (item.my_status === 'proposed' && item.propositions_count > item.approved_count) {
            return { label: t.cta_vote, kind: 'vote' };
        }
        return { label: t.cta_view, kind: 'ghost' };
    }
    if (item.status === 'completed') {
        return { label: t.cta_result, kind: 'result' };
    }
    return { label: t.cta_view, kind: 'ghost' };
}

function progressLabel(item: PreMatchItem): string {
    return t.propositions_progress
        .replace(':approved', String(item.approved_count))
        .replace(':total', String(item.propositions_count));
}

function extraParticipants(item: PreMatchItem): number {
    return Math.max(0, item.participants_count - item.participants.slice(0, 5).length);
}

function itemLabel(item: PreMatchItem): string {
    const parts = [
        `${item.match.home.name} ${t.vs} ${item.match.away.name}`,
        formatDate(item.match.date),
        statusLabel(item),
        `${t.penalty}: ${penaltyLabel(item.penalty)}`,
    ];
    if (item.match.score) {
        parts.push(`${item.match.score.home}-${item.match.score.away}`);
    }
    if (item.propositions_count > 0) {
        parts.push(progressLabel(item));
    }
    if (item.participants_count > 0) {
        parts.push(t.participants_label.replace(':count', String(item.participants_count)));
    }
    parts.push(cta(item).label);
    return parts.join(', ');
}

onMounted(() => {
    load();
    let seen = false;
    try {
        seen = window.localStorage.getItem(HOWTO_KEY) === '1';
    } catch {
        seen = true; // sin almacenamiento no se insiste en cada visita
    }
    if (!seen) {
        howToOpen.value = true;
    }
});
</script>

<template>
    <section class="pml" :class="{ 'pml--dark': isDark }" :aria-busy="status === 'loading' ? 'true' : 'false'" :aria-label="t.title">
        <!-- Cabecera compacta -->
        <header class="pml__hero" :class="{ 'pml__hero--image': coverReady }" :style="coverStyle">
            <div class="pml__hero-top">
                <a class="pml__back" :href="groupUrl" :aria-label="t.back" :title="t.back">
                    <i class="fas fa-arrow-left" aria-hidden="true"></i>
                </a>
                <div class="pml__hero-text">
                    <h1 class="pml__title"><i class="fas fa-fire pml__fire" aria-hidden="true"></i> {{ t.title }}</h1>
                    <p class="pml__subtitle">{{ t.subtitle }}</p>
                </div>
            </div>
            <div class="pml__hero-actions">
                <button v-if="status === 'ready' && data?.can_create" type="button" class="pml__create" @click="openCreate">
                    <i class="fas fa-plus" aria-hidden="true"></i> {{ t.create }}
                </button>
                <button type="button" class="pml__howto-btn" @click="openHowTo">
                    <i class="fas fa-circle-info" aria-hidden="true"></i>
                    <span>{{ t.how_to_play }}</span>
                </button>
            </div>
        </header>

        <!-- Filtros (segmented control con contadores) -->
        <div v-if="status === 'ready' && totalCount > 0" class="pml__filters" role="tablist" :aria-label="t.filters">
            <button
                v-for="item in filters"
                :key="item.key"
                type="button"
                role="tab"
                class="pml__chip"
                :class="[`pml__chip--${item.key}`, { 'pml__chip--on': filter === item.key }]"
                :aria-selected="filter === item.key ? 'true' : 'false'"
                @click="filter = item.key"
            >
                <span class="pml__chip-count">{{ item.count }}</span>
                <span class="pml__chip-label">{{ item.label }}</span>
            </button>
        </div>

        <!-- Cargando -->
        <div v-if="status === 'loading'" class="pml__skeleton" aria-hidden="true">
            <span class="pml__sk pml__sk--chips"></span>
            <span v-for="n in 4" :key="n" class="pml__sk pml__sk--row"></span>
        </div>

        <!-- Error -->
        <div v-else-if="status === 'error'" class="pml__notice" :class="`pml__notice--${errorKind}`" role="alert">
            <i
                class="fas"
                :class="errorKind === 'forbidden' ? 'fa-lock' : errorKind === 'session' ? 'fa-user-clock' : 'fa-triangle-exclamation'"
                aria-hidden="true"
            ></i>
            <span>{{ errorMessage }}</span>
            <template v-if="errorKind === 'session'">
                <button type="button" class="pml__action" @click="reloadPage">{{ t.reload }}</button>
                <a class="pml__action" :href="loginUrl">{{ t.login }}</a>
            </template>
            <button v-else-if="errorKind !== 'forbidden'" type="button" class="pml__action" @click="load">{{ t.retry }}</button>
        </div>

        <template v-else>
            <!-- Vacio -->
            <div v-if="visibleItems.length === 0" class="pml__empty">
                <span class="pml__empty-icon" aria-hidden="true"><i class="fas" :class="totalCount === 0 ? 'fa-fire' : 'fa-inbox'"></i></span>
                <p>{{ emptyText }}</p>
                <button v-if="totalCount === 0 && data?.can_create" type="button" class="pml__create pml__create--inline" @click="openCreate">
                    <i class="fas fa-fire" aria-hidden="true"></i> {{ t.create_first }}
                </button>
                <button v-else-if="totalCount === 0" type="button" class="pml__action" @click="openHowTo">{{ t.how_to_play }}</button>
            </div>

            <!-- Lista -->
            <ul v-else class="pml__list">
                <li v-for="item in visibleItems" :key="item.id">
                    <a class="pml-card" :class="`pml-card--${item.status}`" :href="item.url" :aria-label="itemLabel(item)">
                        <div class="pml-card__main">
                            <span class="pml-card__crests" aria-hidden="true">
                                <template v-for="side in (['home', 'away'] as const)" :key="side">
                                    <span class="pml-card__crest">
                                        <img
                                            v-if="imageOk(`c-${item.id}-${side}`, item.match[side].crest_url)"
                                            :src="item.match[side].crest_url!"
                                            alt=""
                                            loading="lazy"
                                            @error="markBroken(`c-${item.id}-${side}`)"
                                        >
                                        <span v-else>{{ initials(item.match[side].name) }}</span>
                                    </span>
                                </template>
                            </span>
                            <span class="pml-card__info" aria-hidden="true">
                                <span class="pml-card__teams">
                                    <span class="pml-card__team">{{ item.match.home.name }}</span>
                                    <span v-if="item.match.score" class="pml-card__score">{{ item.match.score.home }}-{{ item.match.score.away }}</span>
                                    <span v-else class="pml-card__vs">{{ t.vs }}</span>
                                    <span class="pml-card__team">{{ item.match.away.name }}</span>
                                </span>
                                <span class="pml-card__meta">
                                    <span class="pml-card__status">{{ statusLabel(item) }}</span>
                                    <span class="pml-card__date"><i class="fas fa-clock" aria-hidden="true"></i>{{ formatDate(item.match.date) }}</span>
                                </span>
                            </span>
                            <span class="pml-card__cta" :class="`pml-card__cta--${cta(item).kind}`" aria-hidden="true">{{ cta(item).label }}</span>
                        </div>
                        <div class="pml-card__foot" aria-hidden="true">
                            <span class="pml-card__penalty" :class="`pml-card__penalty--${item.penalty.type.toLowerCase()}`">
                                <i class="fas" :class="item.penalty.type === 'POINTS' ? 'fa-heart-crack' : 'fa-person-running'" aria-hidden="true"></i> {{ penaltyLabel(item.penalty) }}
                            </span>
                            <span v-if="item.propositions_count > 0" class="pml-card__progress">
                                <i class="fas fa-lightbulb" aria-hidden="true"></i>{{ progressLabel(item) }}
                            </span>
                            <span v-if="item.participants.length" class="pml-card__people">
                                <span v-for="person in item.participants.slice(0, 5)" :key="person.user_id" class="pml-avatar">
                                    <img
                                        v-if="imageOk(`p-${item.id}-${person.user_id}`, person.avatar_url)"
                                        :src="person.avatar_url!"
                                        alt=""
                                        loading="lazy"
                                        @error="markBroken(`p-${item.id}-${person.user_id}`)"
                                    >
                                    <template v-else>{{ initials(person.name) }}</template>
                                </span>
                                <span v-if="extraParticipants(item) > 0" class="pml-avatar pml-avatar--more">+{{ extraParticipants(item) }}</span>
                            </span>
                        </div>
                    </a>
                </li>
            </ul>

            <!-- Penitencias recientes -->
            <section v-if="penalties.length" class="pml__penalties" :aria-label="t.penalties_title">
                <h2 class="pml__section-title"><i class="fas fa-scale-balanced" aria-hidden="true"></i> {{ t.penalties_title }}</h2>
                <ul class="pml__penalty-list">
                    <li v-for="penalty in visiblePenalties" :key="penalty.id" class="pml-penalty">
                        <span class="pml-avatar pml-avatar--lg" aria-hidden="true">
                            <img
                                v-if="imageOk(`u-${penalty.id}`, penalty.user.avatar_url)"
                                :src="penalty.user.avatar_url!"
                                alt=""
                                loading="lazy"
                                @error="markBroken(`u-${penalty.id}`)"
                            >
                            <template v-else>{{ initials(penalty.user.name) }}</template>
                        </span>
                        <span class="pml-penalty__text">
                            <span class="pml-penalty__name">{{ penalty.user.name }}</span>
                            <span class="pml-penalty__desc">{{ penaltyLabel(penalty) }}</span>
                        </span>
                        <span class="pml-penalty__state" :class="{ 'pml-penalty__state--done': penalty.fulfilled }">
                            {{ penalty.fulfilled ? t.penalty_fulfilled : t.penalty_pending }}
                        </span>
                        <template v-if="penalty.can_mark_paid">
                            <span v-if="payConfirmId === penalty.id" class="pml-penalty__confirm">
                                <button type="button" class="pml-penalty__btn pml-penalty__btn--ok" :disabled="payPending[penalty.id]" @click="markPaid(penalty)">{{ t.pay_confirm_yes }}</button>
                                <button type="button" class="pml-penalty__btn" @click="payConfirmId = null">{{ t.pay_cancel }}</button>
                            </span>
                            <button v-else type="button" class="pml-penalty__btn" :aria-label="t.pay_mark_aria" @click="payConfirmId = penalty.id">
                                <i class="fas fa-check" aria-hidden="true"></i> {{ t.pay_mark }}
                            </button>
                        </template>
                    </li>
                </ul>
                <p v-if="payError" class="pml__muted" role="alert">{{ payError }}</p>
                <button
                    v-if="penalties.length > PENALTIES_PREVIEW"
                    type="button"
                    class="pml__more"
                    :aria-expanded="showAllPenalties ? 'true' : 'false'"
                    @click="showAllPenalties = !showAllPenalties"
                >
                    {{ showAllPenalties ? t.show_less : t.show_all.replace(':count', String(penalties.length)) }}
                </button>
            </section>
        </template>

        <PreMatchHowTo :open="howToOpen" :is-dark="isDark" :i18n="howtoI18n" @close="closeHowTo" />
    </section>
</template>
