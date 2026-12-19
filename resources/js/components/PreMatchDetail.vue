<script setup lang="ts">
import { http, HttpError } from '../shell/http';
import { computed, onBeforeUnmount, onMounted, ref } from 'vue';
import PreMatchHowTo from './PreMatchHowTo.vue';
import PmSheet from './PmSheet.vue';
import { usePreMatchCover } from './usePreMatchCover';

/*
 * Detalle de un Pre Match (contrato C10, T70). Isla Vue sobre GET /groups/{g}/pre-matches/{p}/data.
 * Escrituras con los endpoints existentes de /api (sesion web + CSRF); tras cada escritura se vuelve a pedir el data.
 * Refresco: polling de events_url cada interval_s solo con la pestana visible. La vista Blade es el fallback (patron T62).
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

interface Proposition {
    id: number;
    action: string;
    description: string | null;
    author: Person | null;
    validation_status: 'pending' | 'approved' | 'rejected';
    approvals: number;
    rejections: number;
    votes_needed: number;
    approvers: Person[];
    rejectors: Person[];
    my_vote: null | boolean;
    can_vote: boolean;
    can_delete: boolean;
    created_at: string;
}

interface DetailResponse {
    pre_match: {
        id: number;
        status: 'pending' | 'active' | 'completed' | 'cancelled';
        penalty: { type: 'POINTS' | 'SOCIAL'; points: number | null; description: string | null };
        creator: Person | null;
        created_at: string;
    };
    group: { id: number; name: string; url: string; members_count: number };
    match: null | {
        id: number;
        date: string | null;
        status: string;
        home: Team;
        away: Team;
        score: null | { home: number; away: number };
    };
    me: {
        user_id: number;
        can_propose: boolean;
        can_resolve: boolean;
        is_creator: boolean;
        is_participant?: boolean;
        can_join?: boolean;
        join_block?: null | 'sealed' | 'not_enough_points' | 'not_member';
        can_leave?: boolean;
        points?: number;
    };
    participants?: { user_id: number; name: string; avatar_url: string | null; is_creator: boolean; has_proposition: boolean; can_remove: boolean }[];
    propositions: Proposition[];
    resolution: null | { loser_ids: number[]; resolved_at: string; penalties?: { id: number; user_id: number; fulfilled: boolean; can_mark_paid: boolean }[] };
    polling: { events_url: string; interval_s: number } | null;
}

interface MatchAction {
    id: number;
    title: string;
    description: string | null;
    category: string | null;
    icon: string | null;
}

type ErrorKind = 'session' | 'forbidden' | 'notfound' | 'network' | 'generic';

const props = defineProps<{
    endpoint: string;
    loginUrl: string;
    listUrl: string;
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

const status = ref<'loading' | 'ready' | 'error'>('loading');
const errorKind = ref<ErrorKind | null>(null);
const errorMessage = ref('');
const data = ref<DetailResponse | null>(null);
const announcement = ref('');
const brokenImages = ref(new Set<string>());
const votePending = ref<Record<number, boolean>>({});
const confirmDeleteId = ref<number | null>(null);
const deletingId = ref<number | null>(null);
const howToOpen = ref(false);

// Proponer
const proposeOpen = ref(false);
const proposeAction = ref('');
const proposeDescription = ref('');
const proposeBusy = ref(false);
const proposeError = ref('');
const suggestions = ref<MatchAction[]>([]);
const suggestionsState = ref<'idle' | 'loading' | 'ready' | 'error'>('idle');

// Resolver
const resolveOpen = ref(false);
const resolveSelected = ref<number[]>([]);
const resolveConfirm = ref(false);
const resolveBusy = ref(false);
const resolveError = ref('');

// Polling
let pollTimer: number | null = null;
let lastEventId: number | null = null;
let pollBackoff = 1;
let pollStopped = false;
let refreshQueued = false;

const preMatch = computed(() => data.value?.pre_match ?? null);
const propositions = computed(() => data.value?.propositions ?? []);
const approvedCount = computed(() => propositions.value.filter((p) => p.validation_status === 'approved').length);
const me = computed(() => data.value?.me ?? null);
const participants = computed(() => data.value?.participants ?? []);
// C21: solo los participantes proponen
const canPropose = computed(() => !!me.value?.can_propose && me.value?.is_participant !== false);
const showJoinCard = computed(() => !!me.value && me.value.is_participant === false && preMatch.value?.status !== 'completed' && preMatch.value?.status !== 'cancelled');
const pendingProposers = computed(() => participants.value.filter((p) => !p.has_proposition));
const membersNeeded = computed(() => participants.value.length || data.value?.group.members_count || 0);

// Candidatos a pagar: autores de propuestas APROBADAS (C19), sin duplicados
const resolveCandidates = computed(() => {
    const byUser = new Map<number, { person: Person; actions: string[] }>();
    propositions.value.forEach((proposition) => {
        if (!proposition.author || proposition.validation_status !== 'approved') {
            return;
        }
        const entry = byUser.get(proposition.author.user_id) ?? { person: proposition.author, actions: [] };
        entry.actions.push(proposition.action);
        byUser.set(proposition.author.user_id, entry);
    });
    return [...byUser.values()];
});

const losers = computed(() => {
    const ids = data.value?.resolution?.loser_ids ?? [];
    const people = new Map<number, Person>();
    propositions.value.forEach((p) => p.author && people.set(p.author.user_id, p.author));
    const penaltyByUser = new Map((data.value?.resolution?.penalties ?? []).map((pen) => [pen.user_id, pen]));
    return ids.map((id) => ({
        ...(people.get(id) ?? { user_id: id, name: t.unknown_user, avatar_url: null }),
        penalty: penaltyByUser.get(id) ?? null,
    }));
});

// ---------- Red ----------
async function send<T = any>(url: string, method = 'GET', body?: unknown): Promise<T> {
    return http<T>(url, { method, body });
}

function describeError(error: unknown): { kind: ErrorKind; message: string } {
    const code = error instanceof HttpError ? error.status : 0;
    if (code === 401 || code === 419) {
        return { kind: 'session', message: t.error_session_expired };
    }
    if (code === 403) {
        return { kind: 'forbidden', message: (error as HttpError).serverMessage || t.error_forbidden };
    }
    if (code === 404) {
        return { kind: 'notfound', message: t.error_not_found };
    }
    if (code === 0) {
        return { kind: 'network', message: t.error_network };
    }
    return { kind: 'generic', message: t.error_generic };
}

// Mensaje para errores de escritura: codigos del contrato C10 traducidos; si no, el del servidor o uno generico
function writeErrorMessage(error: unknown): string {
    if (error instanceof HttpError) {
        if (error.status === 401 || error.status === 419) {
            return t.error_session_expired;
        }
        if (error.status === 0) {
            return t.error_network;
        }
        // 'forbidden' en escritura = accion no permitida (distinto del 403 de lectura)
        const key = error.code === 'forbidden' ? 'error_forbidden_action' : `error_${error.code}`;
        if (error.code && t[key] !== key) {
            return t[key];
        }
        const firstField = error.body?.errors ? Object.values(error.body.errors as Record<string, string[]>)[0]?.[0] : null;
        return firstField || error.serverMessage || t.error_generic;
    }
    return t.error_generic;
}

async function load() {
    status.value = 'loading';
    errorKind.value = null;
    props.onFallback?.(false);
    try {
        data.value = await send<DetailResponse>(props.endpoint);
        status.value = 'ready';
        props.onReady?.();
        startPolling();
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

// Vuelve a pedir el data sin pasar por "cargando" (tras escrituras y eventos)
async function refresh(announce = '') {
    try {
        data.value = await send<DetailResponse>(props.endpoint);
        if (announce) {
            announcement.value = announce;
        }
    } catch (error) {
        const described = describeError(error);
        if (described.kind === 'session' || described.kind === 'forbidden') {
            stopPolling();
            window.showErrorToast?.(described.message);
        }
    }
}

// ---------- Polling de eventos ----------
function scheduleNext(delayMs: number) {
    if (pollTimer !== null) {
        window.clearTimeout(pollTimer);
    }
    pollTimer = window.setTimeout(pollOnce, delayMs);
}

async function pollOnce() {
    pollTimer = null;
    const polling = data.value?.polling;
    if (!polling || pollStopped || document.visibilityState === 'hidden') {
        return;
    }
    const interval = Math.max(3, polling.interval_s || 10) * 1000;
    try {
        const url = new URL(polling.events_url, window.location.origin);
        url.searchParams.set('last_id', String(lastEventId ?? 0));
        let body: any;
        try {
            body = await http(url.toString(), { silent: true, redirectOn401: false });
        } catch (error) {
            if (error instanceof HttpError && [401, 403, 419].includes(error.status)) {
                stopPolling();
                return;
            }
            if (error instanceof HttpError && error.status === 429) {
                pollBackoff = Math.min(pollBackoff * 2, 6);
                scheduleNext(interval * pollBackoff);
                return;
            }
            throw error;
        }
        const hadBaseline = lastEventId !== null;
        lastEventId = Number(body?.last_id ?? lastEventId ?? 0);
        pollBackoff = 1;
        // La primera respuesta solo fija la linea base (no son cambios nuevos)
        if (hadBaseline && Array.isArray(body?.events) && body.events.length > 0) {
            await refresh(t.updated_live);
        }
        scheduleNext(interval);
    } catch {
        pollBackoff = Math.min(pollBackoff * 2, 6);
        scheduleNext(interval * pollBackoff);
    }
}

function startPolling() {
    if (!data.value?.polling || pollStopped || pollTimer !== null) {
        return;
    }
    scheduleNext(lastEventId === null ? 0 : (data.value.polling.interval_s || 10) * 1000);
}

function stopPolling() {
    pollStopped = true;
    if (pollTimer !== null) {
        window.clearTimeout(pollTimer);
        pollTimer = null;
    }
}

function onVisibilityChange() {
    if (document.visibilityState === 'hidden') {
        if (pollTimer !== null) {
            window.clearTimeout(pollTimer);
            pollTimer = null;
        }
    } else if (status.value === 'ready' && !pollStopped) {
        // Al volver: comprobar enseguida
        scheduleNext(0);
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

async function markPaid(penalty: { id: number; fulfilled: boolean; can_mark_paid: boolean }) {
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

// ---------- Participantes (C21) ----------
const joinConfirmOpen = ref(false);
const joinBusy = ref(false);
const leaveConfirm = ref(false);
const removeConfirmId = ref<number | null>(null);
const partBusy = ref(false);

function joinBlockText(): string {
    const block = me.value?.join_block;
    const required = preMatch.value?.penalty.points ?? 0;
    if (block === 'sealed') return t.join_block_sealed;
    if (block === 'not_member') return t.join_block_not_member;
    if (block === 'not_enough_points') {
        return t.join_block_points.replace(':required', String(required)).replace(':current', String(me.value?.points ?? 0));
    }
    return '';
}

function partErrorMessage(error: unknown): string {
    if (error instanceof HttpError && error.body?.error === 'not_enough_points') {
        return t.join_block_points
            .replace(':required', String(error.body.required ?? preMatch.value?.penalty.points ?? 0))
            .replace(':current', String(error.body.current ?? me.value?.points ?? 0));
    }
    return writeErrorMessage(error);
}

async function runParticipantAction(url: string, method: string, okText: string) {
    partBusy.value = true;
    try {
        await send(url, method);
        window.showSuccessToast?.(okText);
        await refresh(okText);
    } catch (error) {
        const message = partErrorMessage(error);
        announcement.value = message;
        window.showErrorToast?.(message);
        await refresh();
    } finally {
        partBusy.value = false;
    }
}

async function joinChallenge() {
    if (!preMatch.value || joinBusy.value) return;
    joinBusy.value = true;
    try {
        await runParticipantAction(`/api/pre-matches/${preMatch.value.id}/join`, 'POST', t.joined);
    } finally {
        joinBusy.value = false;
        joinConfirmOpen.value = false;
    }
}

async function leaveChallenge() {
    if (!preMatch.value) return;
    await runParticipantAction(`/api/pre-matches/${preMatch.value.id}/participants/me`, 'DELETE', t.left);
    leaveConfirm.value = false;
}

async function removeParticipant(userId: number) {
    if (!preMatch.value) return;
    await runParticipantAction(`/api/pre-matches/${preMatch.value.id}/participants/${userId}`, 'DELETE', t.removed);
    removeConfirmId.value = null;
}

// ---------- Votar ----------
async function vote(proposition: Proposition, approved: boolean) {
    if (!proposition.can_vote || votePending.value[proposition.id] || !data.value || proposition.my_vote === approved) {
        return;
    }
    const snapshot = JSON.parse(JSON.stringify(proposition)) as Proposition;
    // Optimista
    // (C19: se puede cambiar el voto mientras el desafio este abierto; can_vote sigue a true)
    if (proposition.my_vote === true) {
        proposition.approvals = Math.max(0, proposition.approvals - 1);
    } else if (proposition.my_vote === false) {
        proposition.rejections = Math.max(0, proposition.rejections - 1);
    }
    proposition.my_vote = approved;
    if (approved) {
        proposition.approvals += 1;
    } else {
        proposition.rejections += 1;
    }
    votePending.value = { ...votePending.value, [proposition.id]: true };
    announcement.value = approved ? t.vote_sent_approve : t.vote_sent_reject;
    try {
        await send(`/api/pre-match-propositions/${proposition.id}/vote`, 'POST', { approved });
        await refresh(t.vote_saved);
    } catch (error) {
        // Rollback
        const list = data.value?.propositions ?? [];
        const index = list.findIndex((item) => item.id === snapshot.id);
        if (index >= 0) {
            list.splice(index, 1, snapshot);
        }
        const message = writeErrorMessage(error);
        announcement.value = message;
        window.showErrorToast?.(message);
    } finally {
        votePending.value = { ...votePending.value, [proposition.id]: false };
    }
}

// ---------- Borrar ----------
async function removeProposition(proposition: Proposition) {
    deletingId.value = proposition.id;
    try {
        await send(`/api/pre-match-propositions/${proposition.id}`, 'DELETE');
        confirmDeleteId.value = null;
        window.showSuccessToast?.(t.deleted);
        await refresh(t.deleted);
    } catch (error) {
        const message = writeErrorMessage(error);
        announcement.value = message;
        window.showErrorToast?.(message);
    } finally {
        deletingId.value = null;
    }
}

// ---------- Proponer ----------
async function loadSuggestions() {
    if (suggestionsState.value === 'loading' || suggestionsState.value === 'ready') {
        return;
    }
    suggestionsState.value = 'loading';
    try {
        const list = await send<MatchAction[]>('/api/match-actions');
        suggestions.value = Array.isArray(list) ? list.slice(0, 12) : [];
        suggestionsState.value = 'ready';
    } catch {
        suggestionsState.value = 'error';
    }
}

function openPropose() {
    proposeError.value = '';
    proposeOpen.value = true;
    loadSuggestions();
}

function useSuggestion(action: MatchAction) {
    proposeAction.value = action.title.slice(0, 255);
    if (action.description && !proposeDescription.value) {
        proposeDescription.value = action.description.slice(0, 1000);
    }
    // Popularidad: informativo, sin esperar ni avisar si falla
    send(`/api/match-actions/${action.id}/popularity`, 'POST').catch(() => undefined);
    document.getElementById('pmd-propose-action')?.focus();
}

async function submitProposal() {
    const action = proposeAction.value.trim();
    if (!action || proposeBusy.value || !preMatch.value) {
        proposeError.value = action ? '' : t.propose_required;
        return;
    }
    proposeBusy.value = true;
    proposeError.value = '';
    try {
        await send(`/api/pre-matches/${preMatch.value.id}/propositions`, 'POST', {
            action,
            description: proposeDescription.value.trim() || null,
        });
        proposeOpen.value = false;
        proposeAction.value = '';
        proposeDescription.value = '';
        window.showSuccessToast?.(t.proposed);
        await refresh(t.proposed);
    } catch (error) {
        proposeError.value = writeErrorMessage(error);
    } finally {
        proposeBusy.value = false;
    }
}

// ---------- Resolver ----------
function openResolve() {
    resolveSelected.value = [];
    resolveConfirm.value = false;
    resolveError.value = '';
    resolveOpen.value = true;
}

function toggleLoser(userId: number) {
    resolveConfirm.value = false;
    resolveSelected.value = resolveSelected.value.includes(userId)
        ? resolveSelected.value.filter((id) => id !== userId)
        : [...resolveSelected.value, userId];
}

async function submitResolve() {
    // Sin nadie marcado = "todos cumplieron": se cierra sin castigos (loser_ids: [], T73/T74)
    if (!preMatch.value || resolveBusy.value) {
        return;
    }
    if (!resolveConfirm.value) {
        resolveConfirm.value = true;
        return;
    }
    resolveBusy.value = true;
    resolveError.value = '';
    try {
        await send(`/api/pre-matches/${preMatch.value.id}/resolve`, 'PUT', {
            loser_ids: resolveSelected.value,
            penalty_points: preMatch.value.penalty.points ?? 0,
        });
        resolveOpen.value = false;
        window.showSuccessToast?.(t.resolved);
        await refresh(t.resolved);
    } catch (error) {
        resolveError.value = writeErrorMessage(error);
        resolveConfirm.value = false;
    } finally {
        resolveBusy.value = false;
    }
}

// ---------- Formato ----------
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

function imageOk(key: string, url: string | null | undefined): boolean {
    return !!url && !brokenImages.value.has(key);
}

function markBroken(key: string) {
    brokenImages.value = new Set(brokenImages.value).add(key);
}

function formatDate(iso: string | null | undefined): string {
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

function penaltyLabel(): string {
    const penalty = preMatch.value?.penalty;
    if (!penalty) {
        return '';
    }
    if (penalty.type === 'POINTS') {
        return t.penalty_points.replace(':points', String(penalty.points ?? 0));
    }
    return penalty.description || t.penalty_social;
}

function progressPct(proposition: Proposition): number {
    if (proposition.votes_needed <= 0) {
        return 0;
    }
    return Math.max(0, Math.min(100, Math.round((proposition.approvals / proposition.votes_needed) * 100)));
}

function approvalsLabel(proposition: Proposition): string {
    return t.approvals_of.replace(':approvals', String(proposition.approvals)).replace(':needed', String(proposition.votes_needed));
}

function peopleLabel(people: Person[], total: number, key: string): string {
    const names = people.map((person) => person.name).join(', ');
    const extra = total - people.length;
    return t[key].replace(':names', names) + (extra > 0 ? ` ${t.and_more.replace(':count', String(extra))}` : '');
}

function isMine(proposition: Proposition): boolean {
    return !!me.value && proposition.author?.user_id === me.value.user_id;
}

function reloadPage() {
    window.location.reload();
}

onMounted(() => {
    document.addEventListener('visibilitychange', onVisibilityChange);
    load();
});

onBeforeUnmount(() => {
    document.removeEventListener('visibilitychange', onVisibilityChange);
    stopPolling();
});
</script>

<template>
    <section class="pml pmd" :class="{ 'pml--dark': isDark }" :aria-busy="status === 'loading' ? 'true' : 'false'" :aria-label="t.title">
        <p class="gr__sr" aria-live="polite">{{ announcement }}</p>

        <!-- Cargando -->
        <div v-if="status === 'loading'" class="pml__skeleton" aria-hidden="true">
            <span class="pml__sk pmd__sk-hero"></span>
            <span v-for="n in 3" :key="n" class="pml__sk pml__sk--row"></span>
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
            <a v-else-if="errorKind === 'forbidden' || errorKind === 'notfound'" class="pml__action" :href="listUrl">{{ t.back }}</a>
            <button v-else type="button" class="pml__action" @click="load">{{ t.retry }}</button>
        </div>

        <template v-else-if="data && preMatch">
            <!-- Cabecera: partido, estado y penitencia -->
            <header class="pml__hero pmd__hero" :class="{ 'pml__hero--image': coverReady }" :style="coverStyle">
                <div class="pml__hero-top">
                    <a class="pml__back" :href="listUrl" :aria-label="t.back" :title="t.back">
                        <i class="fas fa-arrow-left" aria-hidden="true"></i>
                    </a>
                    <span class="pmd__eyebrow"><i class="fas fa-fire pml__fire" aria-hidden="true"></i> {{ t.eyebrow }}</span>
                    <span class="pmd__status" :class="`pmd__status--${preMatch.status}`">{{ t[`status_${preMatch.status}`] }}</span>
                    <button type="button" class="pml__back pmd__info" :aria-label="t.how_to_play" :title="t.how_to_play" @click="howToOpen = true">
                        <i class="fas fa-info" aria-hidden="true"></i>
                    </button>
                </div>

                <div v-if="data.match" class="pmd__match">
                    <div v-for="side in (['home', 'away'] as const)" :key="side" class="pmd__team" :class="`pmd__team--${side}`">
                        <span class="pmd__crest" aria-hidden="true">
                            <img
                                v-if="imageOk(`c-${side}`, data.match[side].crest_url)"
                                :src="data.match[side].crest_url!"
                                alt=""
                                @error="markBroken(`c-${side}`)"
                            >
                            <span v-else>{{ initials(data.match[side].name) }}</span>
                        </span>
                        <span class="pmd__team-name">{{ data.match[side].name }}</span>
                    </div>
                    <div class="pmd__center">
                        <span v-if="data.match.score" class="pmd__score">{{ data.match.score.home }} - {{ data.match.score.away }}</span>
                        <span v-else class="pmd__vs">{{ t.vs }}</span>
                        <span class="pmd__date">{{ formatDate(data.match.date) }}</span>
                    </div>
                </div>

                <div class="pmd__penalty" :class="`pmd__penalty--${preMatch.penalty.type.toLowerCase()}`">
                    <span class="pmd__penalty-icon" aria-hidden="true"><i class="fas" :class="preMatch.penalty.type === 'POINTS' ? 'fa-heart-crack' : 'fa-person-running'"></i></span>
                    <span>
                        <span class="pmd__penalty-label">{{ t.penalty_for_losers }}</span>
                        <strong class="pmd__penalty-value">{{ penaltyLabel() }}</strong>
                    </span>
                </div>

                <p v-if="preMatch.creator" class="pmd__creator">{{ t.created_by.replace(':name', preMatch.creator.name) }}</p>
            </header>

            <!-- Unirme al desafio (C21) -->
            <section v-if="showJoinCard" class="pmd-join" :aria-label="t.join_title">
                <h2 class="pml__section-title"><i class="fas fa-user-plus" aria-hidden="true"></i> {{ t.join_title }}</h2>
                <p class="pmd__muted">{{ t.join_text }}</p>
                <p v-if="me?.join_block" class="pmd-join__block" role="status"><i class="fas fa-lock" aria-hidden="true"></i> {{ joinBlockText() }}</p>
                <template v-else-if="joinConfirmOpen">
                    <p class="pmd-form__warning" role="status">{{ t.join_confirm.replace(':penalty', penaltyLabel()) }}</p>
                    <div class="pmd-join__row">
                        <button type="button" class="pml__create pmd__cta" :disabled="joinBusy" @click="joinChallenge">{{ joinBusy ? t.sending : t.join_confirm_yes }}</button>
                        <button type="button" class="pmd-link" :disabled="joinBusy" @click="joinConfirmOpen = false">{{ t.cancel }}</button>
                    </div>
                </template>
                <button v-else type="button" class="pml__create pmd__cta" @click="joinConfirmOpen = true">
                    <i class="fas fa-user-plus" aria-hidden="true"></i> {{ t.join }}
                </button>
            </section>

            <!-- Acciones principales -->
            <div v-if="canPropose || me?.can_resolve" class="pmd__actions">
                <button v-if="canPropose" type="button" class="pml__create pmd__cta" @click="openPropose">
                    <i class="fas fa-lightbulb" aria-hidden="true"></i> {{ t.propose }}
                </button>
                <button v-if="me?.can_resolve" type="button" class="pmd__cta pmd__cta--resolve" @click="openResolve">
                    <i class="fas fa-gavel" aria-hidden="true"></i> {{ t.resolve }}
                </button>
            </div>

            <!-- Participantes (C21) -->
            <section v-if="participants.length" class="pml__penalties pmd-parts" :aria-label="t.participants_title">
                <h2 class="pml__section-title"><i class="fas fa-users" aria-hidden="true"></i> {{ t.participants_title }} ({{ participants.length }})</h2>
                <ul class="pml__penalty-list">
                    <li v-for="person in participants" :key="person.user_id" class="pml-penalty">
                        <span class="pml-avatar pml-avatar--lg" aria-hidden="true">
                            <img v-if="imageOk(`p-${person.user_id}`, person.avatar_url)" :src="person.avatar_url!" alt="" @error="markBroken(`p-${person.user_id}`)">
                            <template v-else>{{ initials(person.name) }}</template>
                        </span>
                        <span class="pml-penalty__text">
                            <span class="pml-penalty__name">{{ person.name }}<template v-if="person.user_id === me?.user_id"> ({{ t.you }})</template></span>
                            <span class="pml-penalty__desc">
                                {{ person.is_creator ? t.participant_creator + ' · ' : '' }}{{ person.has_proposition ? t.participant_proposed : t.participant_missing }}
                            </span>
                        </span>
                        <template v-if="person.can_remove">
                            <span v-if="removeConfirmId === person.user_id" class="pml-penalty__confirm">
                                <button type="button" class="pml-penalty__btn pml-penalty__btn--ok" :disabled="partBusy" @click="removeParticipant(person.user_id)">{{ t.remove_yes }}</button>
                                <button type="button" class="pml-penalty__btn" @click="removeConfirmId = null">{{ t.cancel }}</button>
                            </span>
                            <button v-else type="button" class="pml-penalty__btn" :aria-label="t.remove_aria.replace(':name', person.name)" @click="removeConfirmId = person.user_id">
                                {{ t.remove }}
                            </button>
                        </template>
                    </li>
                </ul>
                <p v-if="removeConfirmId !== null" class="pmd-form__warning" role="status">{{ t.remove_confirm }}</p>
                <p v-if="preMatch.status === 'pending' && pendingProposers.length" class="pmd__muted">
                    {{ t.waiting_for.replace(':names', pendingProposers.map((p) => p.name).join(', ')) }}
                </p>
                <template v-if="me?.can_leave">
                    <p v-if="leaveConfirm" class="pmd-form__warning" role="status">{{ t.leave_confirm }}</p>
                    <div v-if="leaveConfirm" class="pmd-join__row">
                        <button type="button" class="pml-penalty__btn pml-penalty__btn--ok" :disabled="partBusy" @click="leaveChallenge">{{ t.leave_yes }}</button>
                        <button type="button" class="pmd-link" @click="leaveConfirm = false">{{ t.cancel }}</button>
                    </div>
                    <button v-else type="button" class="pmd-link pmd-link--danger" @click="leaveConfirm = true">
                        <i class="fas fa-right-from-bracket" aria-hidden="true"></i> {{ t.leave }}
                    </button>
                </template>
            </section>

            <!-- Resolucion -->
            <section v-if="data.resolution" class="pml__penalties pmd__resolution" :aria-label="t.resolution_title">
                <h2 class="pml__section-title"><i class="fas fa-scale-balanced" aria-hidden="true"></i> {{ t.resolution_title }}</h2>
                <p v-if="losers.length === 0" class="pmd__muted">{{ t.no_losers }}</p>
                <ul v-else class="pml__penalty-list">
                    <li v-for="loser in losers" :key="loser.user_id" class="pml-penalty">
                        <span class="pml-avatar pml-avatar--lg" aria-hidden="true">
                            <img v-if="imageOk(`l-${loser.user_id}`, loser.avatar_url)" :src="loser.avatar_url!" alt="" @error="markBroken(`l-${loser.user_id}`)">
                            <template v-else>{{ initials(loser.name) }}</template>
                        </span>
                        <span class="pml-penalty__text">
                            <span class="pml-penalty__name">{{ loser.name }}</span>
                            <span class="pml-penalty__desc">{{ penaltyLabel() }}</span>
                        </span>
                        <template v-if="loser.penalty">
                            <span class="pml-penalty__state" :class="{ 'pml-penalty__state--done': loser.penalty.fulfilled }">
                                {{ loser.penalty.fulfilled ? t.penalty_fulfilled : t.penalty_pending }}
                            </span>
                            <template v-if="loser.penalty.can_mark_paid">
                                <span v-if="payConfirmId === loser.penalty.id" class="pml-penalty__confirm">
                                    <button type="button" class="pml-penalty__btn pml-penalty__btn--ok" :disabled="payPending[loser.penalty.id]" @click="markPaid(loser.penalty)">{{ t.pay_confirm_yes }}</button>
                                    <button type="button" class="pml-penalty__btn" @click="payConfirmId = null">{{ t.pay_cancel }}</button>
                                </span>
                                <button v-else type="button" class="pml-penalty__btn" :aria-label="t.pay_mark_aria" @click="payConfirmId = loser.penalty.id">
                                    <i class="fas fa-check" aria-hidden="true"></i> {{ t.pay_mark }}
                                </button>
                            </template>
                        </template>
                    </li>
                </ul>
                <p v-if="payError" class="pmd__muted" role="alert">{{ payError }}</p>
            </section>

            <!-- Propuestas -->
            <section class="pmd__props" :aria-label="t.propositions_title">
                <div class="pmd__props-head">
                    <h2 class="pml__section-title">{{ t.propositions_title }}</h2>
                    <span v-if="propositions.length" class="pmd__summary">
                        {{ t.accepted_summary.replace(':approved', String(approvedCount)).replace(':total', String(propositions.length)) }}
                    </span>
                </div>
                <p class="pmd__rule">{{ t.unanimity_rule.replace(':members', String(membersNeeded)) }}</p>

                <div v-if="propositions.length === 0" class="pml__empty">
                    <span class="pml__empty-icon" aria-hidden="true"><i class="fas fa-lightbulb"></i></span>
                    <p>{{ canPropose ? t.empty_can_propose : t.empty }}</p>
                    <button v-if="canPropose" type="button" class="pml__create pml__create--inline" @click="openPropose">
                        <i class="fas fa-lightbulb" aria-hidden="true"></i> {{ t.propose_first }}
                    </button>
                </div>

                <ul v-else class="pml__list">
                    <li
                        v-for="proposition in propositions"
                        :key="proposition.id"
                        class="pmd-prop"
                        :class="[
                            `pmd-prop--${proposition.validation_status}`,
                            { 'pmd-prop--mine': isMine(proposition), 'pmd-prop--voted-yes': proposition.my_vote === true, 'pmd-prop--voted-no': proposition.my_vote === false },
                        ]"
                    >
                        <div class="pmd-prop__head">
                            <span class="pml-avatar pml-avatar--lg" aria-hidden="true">
                                <img
                                    v-if="proposition.author && imageOk(`a-${proposition.id}`, proposition.author.avatar_url)"
                                    :src="proposition.author.avatar_url!"
                                    alt=""
                                    loading="lazy"
                                    @error="markBroken(`a-${proposition.id}`)"
                                >
                                <template v-else>{{ initials(proposition.author?.name ?? '?') }}</template>
                            </span>
                            <span class="pmd-prop__who">
                                <span class="pmd-prop__author">
                                    {{ proposition.author?.name ?? t.unknown_user }}<template v-if="isMine(proposition)"> ({{ t.you }})</template>
                                </span>
                                <span class="pmd-prop__state">{{ t[`prop_${proposition.validation_status}`] }}</span>
                            </span>
                        </div>

                        <p class="pmd-prop__action">{{ proposition.action }}</p>
                        <p v-if="proposition.description" class="pmd-prop__desc">{{ proposition.description }}</p>

                        <div class="pmd-prop__progress">
                            <div
                                class="pmd-prop__bar"
                                role="progressbar"
                                :aria-valuenow="proposition.approvals"
                                aria-valuemin="0"
                                :aria-valuemax="proposition.votes_needed"
                                :aria-label="approvalsLabel(proposition)"
                            >
                                <span :style="{ width: `${progressPct(proposition)}%` }"></span>
                            </div>
                            <span class="pmd-prop__count">{{ approvalsLabel(proposition) }}</span>
                        </div>

                        <div v-if="proposition.approvals || proposition.rejections" class="pmd-prop__voters">
                            <span
                                v-if="proposition.approvals"
                                class="pmd-prop__group pmd-prop__group--yes"
                                :title="peopleLabel(proposition.approvers, proposition.approvals, 'approved_by')"
                            >
                                <i class="fas fa-check" aria-hidden="true"></i>
                                <span class="pml-card__people">
                                    <span v-for="person in proposition.approvers" :key="person.user_id" class="pml-avatar" aria-hidden="true">
                                        <img
                                            v-if="imageOk(`y-${proposition.id}-${person.user_id}`, person.avatar_url)"
                                            :src="person.avatar_url!"
                                            alt=""
                                            loading="lazy"
                                            @error="markBroken(`y-${proposition.id}-${person.user_id}`)"
                                        >
                                        <template v-else>{{ initials(person.name) }}</template>
                                    </span>
                                </span>
                                <span class="gr__sr">{{ peopleLabel(proposition.approvers, proposition.approvals, 'approved_by') }}</span>
                                <span aria-hidden="true">{{ proposition.approvals }}</span>
                            </span>
                            <span
                                v-if="proposition.rejections"
                                class="pmd-prop__group pmd-prop__group--no"
                                :title="peopleLabel(proposition.rejectors, proposition.rejections, 'rejected_by')"
                            >
                                <i class="fas fa-xmark" aria-hidden="true"></i>
                                <span class="pml-card__people">
                                    <span v-for="person in proposition.rejectors" :key="person.user_id" class="pml-avatar" aria-hidden="true">
                                        <img
                                            v-if="imageOk(`n-${proposition.id}-${person.user_id}`, person.avatar_url)"
                                            :src="person.avatar_url!"
                                            alt=""
                                            loading="lazy"
                                            @error="markBroken(`n-${proposition.id}-${person.user_id}`)"
                                        >
                                        <template v-else>{{ initials(person.name) }}</template>
                                    </span>
                                </span>
                                <span class="gr__sr">{{ peopleLabel(proposition.rejectors, proposition.rejections, 'rejected_by') }}</span>
                                <span aria-hidden="true">{{ proposition.rejections }}</span>
                            </span>
                        </div>

                        <!-- Mi voto / botones -->
                        <p v-if="proposition.my_vote !== null" class="pmd-prop__myvote" :class="proposition.my_vote ? 'is-yes' : 'is-no'">
                            <i class="fas" :class="proposition.my_vote ? 'fa-thumbs-up' : 'fa-thumbs-down'" aria-hidden="true"></i>
                            {{ proposition.my_vote ? t.my_vote_yes : t.my_vote_no }}
                            <span v-if="votePending[proposition.id]" class="gq-option__spinner" aria-hidden="true"></span>
                        </p>
                        <div v-if="proposition.can_vote" class="pmd-prop__vote">
                            <button v-if="proposition.my_vote !== true" type="button" class="pmd-vote pmd-vote--yes" :disabled="votePending[proposition.id]" @click="vote(proposition, true)">
                                <i class="fas fa-thumbs-up" aria-hidden="true"></i> {{ t.approve }}
                            </button>
                            <button v-if="proposition.my_vote !== false" type="button" class="pmd-vote pmd-vote--no" :disabled="votePending[proposition.id]" @click="vote(proposition, false)">
                                <i class="fas fa-thumbs-down" aria-hidden="true"></i> {{ t.reject }}
                            </button>
                        </div>

                        <!-- Borrar mi propuesta -->
                        <div v-if="proposition.can_delete" class="pmd-prop__delete">
                            <template v-if="confirmDeleteId === proposition.id">
                                <span class="pmd-prop__confirm-text">{{ t.delete_confirm }}</span>
                                <button type="button" class="pmd-link pmd-link--danger" :disabled="deletingId === proposition.id" @click="removeProposition(proposition)">
                                    {{ deletingId === proposition.id ? t.deleting : t.delete_yes }}
                                </button>
                                <button type="button" class="pmd-link" :disabled="deletingId === proposition.id" @click="confirmDeleteId = null">{{ t.cancel }}</button>
                            </template>
                            <button v-else type="button" class="pmd-link pmd-link--danger" @click="confirmDeleteId = proposition.id">
                                <i class="fas fa-trash-can" aria-hidden="true"></i> {{ t.delete }}
                            </button>
                        </div>
                    </li>
                </ul>
            </section>
        </template>

        <!-- Proponer -->
        <PmSheet :open="proposeOpen" :title="t.propose_title" :close-label="t.close" :is-dark="isDark" :busy="proposeBusy" @close="proposeOpen = false">
            <form id="pmd-propose-form" class="pmd-form" novalidate @submit.prevent="submitProposal">
                <label class="pmd-form__label" for="pmd-propose-action">{{ t.propose_action_label }}</label>
                <input
                    id="pmd-propose-action"
                    v-model="proposeAction"
                    data-autofocus
                    class="pmd-form__input"
                    type="text"
                    maxlength="255"
                    required
                    :placeholder="t.propose_action_placeholder"
                    :aria-invalid="proposeError ? 'true' : 'false'"
                    aria-describedby="pmd-propose-error"
                >
                <label class="pmd-form__label" for="pmd-propose-desc">{{ t.propose_description_label }}</label>
                <textarea
                    id="pmd-propose-desc"
                    v-model="proposeDescription"
                    class="pmd-form__input pmd-form__textarea"
                    maxlength="1000"
                    rows="2"
                    :placeholder="t.propose_description_placeholder"
                ></textarea>
                <p id="pmd-propose-error" class="pmd-form__error" role="alert">{{ proposeError }}</p>

                <div class="pmd-suggest">
                    <p class="pmd-form__label">{{ t.suggestions }}</p>
                    <p v-if="suggestionsState === 'loading'" class="pmd__muted">{{ t.suggestions_loading }}</p>
                    <p v-else-if="suggestionsState === 'error'" class="pmd__muted">{{ t.suggestions_error }}</p>
                    <div v-else class="pmd-suggest__list">
                        <button v-for="action in suggestions" :key="action.id" type="button" class="pmd-suggest__chip" @click="useSuggestion(action)">
                            <span v-if="action.icon" aria-hidden="true">{{ action.icon }}</span> {{ action.title }}
                        </button>
                    </div>
                </div>
            </form>
            <template #footer>
                <button type="submit" form="pmd-propose-form" class="pmh__btn pmh__btn--primary" :disabled="proposeBusy">
                    {{ proposeBusy ? t.sending : t.propose_submit }}
                </button>
            </template>
        </PmSheet>

        <!-- Resolver -->
        <PmSheet :open="resolveOpen" :title="t.resolve_title" :close-label="t.close" :is-dark="isDark" :busy="resolveBusy" @close="resolveOpen = false">
            <p class="pmd-form__hint">{{ t.resolve_help.replace(':penalty', penaltyLabel()) }}</p>
            <p v-if="resolveCandidates.length === 0" class="pmd__muted">{{ t.resolve_no_candidates }}</p>
            <ul v-else class="pmd-losers" role="group" :aria-label="t.resolve_title">
                <li v-for="candidate in resolveCandidates" :key="candidate.person.user_id">
                    <label class="pmd-loser" :class="{ 'is-on': resolveSelected.includes(candidate.person.user_id) }">
                        <input
                            type="checkbox"
                            class="pmd-loser__check"
                            :checked="resolveSelected.includes(candidate.person.user_id)"
                            @change="toggleLoser(candidate.person.user_id)"
                        >
                        <span class="pml-avatar pml-avatar--lg" aria-hidden="true">
                            <img
                                v-if="imageOk(`r-${candidate.person.user_id}`, candidate.person.avatar_url)"
                                :src="candidate.person.avatar_url!"
                                alt=""
                                @error="markBroken(`r-${candidate.person.user_id}`)"
                            >
                            <template v-else>{{ initials(candidate.person.name) }}</template>
                        </span>
                        <span class="pml-penalty__text">
                            <span class="pml-penalty__name">{{ candidate.person.name }}</span>
                            <span class="pml-penalty__desc">{{ candidate.actions.join(' · ') }}</span>
                        </span>
                    </label>
                </li>
            </ul>
            <p class="pmd-form__error" role="alert">{{ resolveError }}</p>
            <template #footer>
                <p v-if="resolveConfirm" class="pmd-form__warning" role="status">
                    {{ resolveSelected.length === 0 ? t.resolve_none_confirm : t.resolve_confirm.replace(':count', String(resolveSelected.length)) }}
                </p>
                <button
                    type="button"
                    class="pmh__btn pmh__btn--primary"
                    :class="{ 'pmd-btn--danger': resolveConfirm && resolveSelected.length > 0, 'pmd-btn--ok': resolveSelected.length === 0 }"
                    :disabled="resolveBusy"
                    @click="submitResolve"
                >
                    <template v-if="resolveBusy">{{ t.sending }}</template>
                    <template v-else-if="resolveSelected.length === 0">{{ resolveConfirm ? t.resolve_none_confirm_button : t.resolve_none }}</template>
                    <template v-else>{{ resolveConfirm ? t.resolve_confirm_button : t.resolve_submit.replace(':count', String(resolveSelected.length)) }}</template>
                </button>
            </template>
        </PmSheet>

        <PreMatchHowTo :open="howToOpen" :is-dark="isDark" :i18n="howtoI18n" @close="howToOpen = false" />
    </section>
</template>
