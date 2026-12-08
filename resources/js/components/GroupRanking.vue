<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

/*
 * Ranking del grupo (contrato C7). Isla Vue sobre GET /groups/{group}/ranking/data.
 * El ranking Blade de la pagina es el fallback: se retira (onReady) cuando llega la primera respuesta valida;
 * si la primera carga falla, se vuelve a mostrar (onFallback) y aqui solo queda el aviso con reintento.
 */

interface RankingUser {
    position: number;
    user_id: number;
    name: string;
    avatar_url: string | null;
    points: number;
    correct_answers: number;
    answered: number;
    is_me: boolean;
}

interface RankingMe {
    user_id: number;
    position: number | null;
    points: number;
    gap_to_next: number | null;
    gap_to_leader: number;
}

interface RankingResponse {
    group: { id: number; name: string; members_count: number };
    me: RankingMe;
    users: RankingUser[];
    updated_at: string;
}

type ErrorKind = 'session' | 'forbidden' | 'network' | 'generic';

const props = defineProps<{
    endpoint: string;
    loginUrl: string;
    isDark: boolean;
    locale: string;
    i18n: Record<string, string>;
    onReady?: () => void;
    onFallback?: (show: boolean) => void;
}>();

const PAGE_SIZE = 50;
const MAX_LIMIT = 100;

const t = new Proxy(props.i18n, {
    get: (target, key: string) => target[key] ?? key,
});

const users = ref<RankingUser[]>([]);
const me = ref<RankingMe | null>(null);
const membersCount = ref(0);
const updatedAt = ref<string | null>(null);

const status = ref<'loading' | 'ready' | 'error'>('loading');
const errorKind = ref<ErrorKind | null>(null);
const errorMessage = ref('');
const refreshing = ref(false);
const loadingMore = ref(false);
const loadMoreError = ref(false);
const announcement = ref('');

const rootEl = ref<HTMLElement | null>(null);
const myRowVisible = ref(true);
const rootVisible = ref(false);
let observer: IntersectionObserver | null = null;

const podium = computed(() => users.value.slice(0, 3));
const rest = computed(() => users.value.slice(3));
const hasMore = computed(() => users.value.length < membersCount.value);
const meLoaded = computed(() => users.value.some((user) => user.is_me));
const showStickyMe = computed(
    () => status.value === 'ready' && me.value?.position != null && rootVisible.value && (!meLoaded.value || !myRowVisible.value)
);

// Orden del podio: 2.º, 1.º, 3.º (el lider en el centro)
const podiumOrdered = computed(() => {
    const [first, second, third] = podium.value;
    return [second, first, third].filter(Boolean) as RankingUser[];
});

const gapText = computed(() => {
    if (!me.value || me.value.position == null) {
        return '';
    }
    if (me.value.gap_to_next == null) {
        return t.you_lead;
    }
    const next = t.gap_to_next.replace(':points', String(me.value.gap_to_next));
    if (me.value.gap_to_leader > me.value.gap_to_next) {
        return `${next} · ${t.gap_to_leader.replace(':points', String(me.value.gap_to_leader))}`;
    }
    return next;
});

const updatedLabel = computed(() => {
    if (!updatedAt.value) {
        return '';
    }
    try {
        const time = new Intl.DateTimeFormat(props.locale, { hour: '2-digit', minute: '2-digit' }).format(new Date(updatedAt.value));
        return t.updated_at.replace(':time', time);
    } catch {
        return '';
    }
});

function initials(name: string): string {
    return name
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map((part) => part[0]?.toUpperCase() ?? '')
        .join('') || '?';
}

function onAvatarError(event: Event, user: RankingUser) {
    // Imagen rota: se pasa a iniciales
    (event.target as HTMLImageElement).style.display = 'none';
    user.avatar_url = null;
}

function answeredLabel(user: RankingUser): string {
    return t.correct_of.replace(':correct', String(user.correct_answers)).replace(':answered', String(user.answered));
}

function rowLabel(user: RankingUser): string {
    const parts = [
        t.position_label.replace(':position', String(user.position)),
        user.name + (user.is_me ? ` (${t.you})` : ''),
        `${user.points} ${t.points}`,
        answeredLabel(user),
    ];
    return parts.join(', ');
}

class HttpError extends Error {
    constructor(public status: number, public code?: string, public serverMessage?: string) {
        super(`HTTP ${status}`);
    }
}

async function request(offset: number, limit: number): Promise<RankingResponse> {
    const url = new URL(props.endpoint, window.location.origin);
    url.searchParams.set('limit', String(limit));
    url.searchParams.set('offset', String(offset));

    let response: Response;
    try {
        response = await fetch(url.toString(), {
            headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
        });
    } catch {
        throw new HttpError(0);
    }

    if (!response.ok) {
        let data: any = null;
        try {
            data = await response.json();
        } catch {
            data = null;
        }
        throw new HttpError(response.status, data?.error, data?.message);
    }

    return response.json();
}

function describeError(error: unknown): { kind: ErrorKind; message: string } {
    const status = error instanceof HttpError ? error.status : 0;
    if (status === 401 || status === 419) {
        return { kind: 'session', message: t.error_session_expired };
    }
    if (status === 403) {
        return { kind: 'forbidden', message: (error as HttpError).serverMessage || t.error_forbidden };
    }
    if (status === 0) {
        return { kind: 'network', message: t.error_network };
    }
    return { kind: 'generic', message: t.error_generic };
}

function applyFirstPage(data: RankingResponse) {
    users.value = Array.isArray(data.users) ? data.users : [];
    me.value = data.me ?? null;
    membersCount.value = data.group?.members_count ?? users.value.length;
    updatedAt.value = data.updated_at ?? null;
}

async function load() {
    status.value = 'loading';
    errorKind.value = null;
    props.onFallback?.(false);
    try {
        const data = await request(0, PAGE_SIZE);
        applyFirstPage(data);
        status.value = 'ready';
        props.onReady?.();
        await nextTick();
        observeMyRow();
    } catch (error) {
        const described = describeError(error);
        status.value = 'error';
        errorKind.value = described.kind;
        errorMessage.value = described.message;
        // Sesion o permisos: el fallback no aporta nada nuevo; en el resto se vuelve a mostrar
        props.onFallback?.(described.kind === 'network' || described.kind === 'generic');
        if (described.kind === 'session') {
            window.showErrorToast?.(described.message);
        }
    }
}

async function refresh() {
    if (refreshing.value || status.value === 'loading') {
        return;
    }
    if (status.value === 'error') {
        await load();
        return;
    }
    refreshing.value = true;
    errorKind.value = null;
    announcement.value = '';
    try {
        const limit = Math.min(Math.max(PAGE_SIZE, users.value.length), MAX_LIMIT);
        const data = await request(0, limit);
        applyFirstPage(data);
        announcement.value = t.refreshed;
        await nextTick();
        observeMyRow();
    } catch (error) {
        const described = describeError(error);
        // Se conservan los datos que ya habia; el aviso ofrece reintentar
        errorKind.value = described.kind;
        errorMessage.value = described.message;
        announcement.value = described.message;
    } finally {
        refreshing.value = false;
    }
}

async function loadMore() {
    if (loadingMore.value || !hasMore.value) {
        return;
    }
    loadingMore.value = true;
    loadMoreError.value = false;
    try {
        const data = await request(users.value.length, PAGE_SIZE);
        const known = new Set(users.value.map((user) => user.user_id));
        const fresh = (data.users ?? []).filter((user) => !known.has(user.user_id));
        users.value = [...users.value, ...fresh];
        membersCount.value = data.group?.members_count ?? membersCount.value;
        me.value = data.me ?? me.value;
        if (fresh.length === 0) {
            // Nada nuevo (el ranking cambio entre paginas): se da por completo
            membersCount.value = users.value.length;
        }
        announcement.value = t.loaded_more.replace(':count', String(fresh.length));
        await nextTick();
        observeMyRow();
    } catch (error) {
        const described = describeError(error);
        loadMoreError.value = true;
        announcement.value = described.message;
        if (described.kind === 'session') {
            errorKind.value = 'session';
            errorMessage.value = described.message;
        }
    } finally {
        loadingMore.value = false;
    }
}

function scrollToMe() {
    const target = rootEl.value?.querySelector<HTMLElement>('[data-me="true"]');
    if (!target) {
        return;
    }
    const reduceMotion = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    target.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'center' });
    target.focus({ preventScroll: true });
}

function reloadPage() {
    window.location.reload();
}

function observeMyRow() {
    if (!observer) {
        return;
    }
    observer.disconnect();
    if (rootEl.value) {
        observer.observe(rootEl.value);
    }
    const myRow = rootEl.value?.querySelector('[data-me="true"]');
    if (myRow) {
        observer.observe(myRow);
    } else {
        myRowVisible.value = false;
    }
}

onMounted(() => {
    if ('IntersectionObserver' in window) {
        observer = new IntersectionObserver((entries) => {
            entries.forEach((entry) => {
                if (entry.target === rootEl.value) {
                    rootVisible.value = entry.isIntersecting;
                } else {
                    myRowVisible.value = entry.isIntersecting;
                }
            });
        }, { rootMargin: '0px 0px -90px 0px' });
    } else {
        rootVisible.value = true;
    }
    load();
});

onBeforeUnmount(() => {
    observer?.disconnect();
    observer = null;
});

watch(status, (value) => {
    if (value !== 'ready') {
        myRowVisible.value = true;
    }
});
</script>

<template>
    <section
        ref="rootEl"
        class="gr"
        :class="{ 'gr--dark': isDark }"
        :aria-busy="status === 'loading' || refreshing ? 'true' : 'false'"
        :aria-label="t.title"
    >
        <header class="gr__header">
            <h2 class="gr__title">
                <i class="fas fa-crown" aria-hidden="true"></i>
                {{ t.title }}
                <span v-if="status === 'ready'" class="gr__count">{{ membersCount }}</span>
            </h2>
            <span v-if="updatedLabel && status === 'ready'" class="gr__updated">{{ updatedLabel }}</span>
            <button
                type="button"
                class="gr__refresh"
                :disabled="refreshing || status === 'loading'"
                :aria-label="t.refresh"
                :title="t.refresh"
                @click="refresh"
            >
                <i class="fas fa-rotate-right" :class="{ 'gr__spin': refreshing }" aria-hidden="true"></i>
            </button>
        </header>

        <p class="gr__sr" aria-live="polite">{{ announcement }}</p>

        <!-- Cargando -->
        <div v-if="status === 'loading'" class="gr__skeleton" aria-hidden="true">
            <div class="gr__skeleton-podium">
                <span v-for="n in 3" :key="`p${n}`" class="gr__skeleton-block gr__skeleton-block--podium"></span>
            </div>
            <span v-for="n in 4" :key="`r${n}`" class="gr__skeleton-block gr__skeleton-block--row"></span>
        </div>

        <!-- Error en la primera carga -->
        <div v-else-if="status === 'error'" class="gr__notice" :class="`gr__notice--${errorKind}`" role="alert">
            <i
                class="fas"
                :class="errorKind === 'forbidden' ? 'fa-lock' : errorKind === 'session' ? 'fa-user-clock' : 'fa-triangle-exclamation'"
                aria-hidden="true"
            ></i>
            <span>{{ errorMessage }}</span>
            <template v-if="errorKind === 'session'">
                <button type="button" class="gr__action" @click="reloadPage">{{ t.reload }}</button>
                <a class="gr__action" :href="loginUrl">{{ t.login }}</a>
            </template>
            <button v-else-if="errorKind !== 'forbidden'" type="button" class="gr__action" @click="load">{{ t.retry }}</button>
        </div>

        <template v-else>
            <!-- Error al refrescar: se conservan los datos -->
            <div v-if="errorKind" class="gr__notice gr__notice--inline" :class="`gr__notice--${errorKind}`" role="alert">
                <span>{{ errorMessage }}</span>
                <template v-if="errorKind === 'session'">
                    <button type="button" class="gr__action" @click="reloadPage">{{ t.reload }}</button>
                    <a class="gr__action" :href="loginUrl">{{ t.login }}</a>
                </template>
                <button v-else-if="errorKind !== 'forbidden'" type="button" class="gr__action" @click="refresh">{{ t.retry }}</button>
            </div>

            <!-- Vacio -->
            <div v-if="users.length === 0" class="gr__empty">
                <i class="fas fa-chart-line" aria-hidden="true"></i>
                <p>{{ t.empty }}</p>
            </div>

            <template v-else>
                <!-- Podio -->
                <ol class="gr__podium" :class="`gr__podium--n${podiumOrdered.length}`" :aria-label="t.podium">
                    <li
                        v-for="user in podiumOrdered"
                        :key="user.user_id"
                        class="gr__podium-item"
                        :class="[`gr__podium-item--${Math.min(user.position, 3)}`, { 'gr__podium-item--me': user.is_me }]"
                        :data-me="user.is_me ? 'true' : null"
                        :aria-label="rowLabel(user)"
                        :tabindex="user.is_me ? -1 : undefined"
                    >
                        <span class="gr__podium-avatar">
                            <img
                                v-if="user.avatar_url"
                                :src="user.avatar_url"
                                alt=""
                                loading="lazy"
                                width="56"
                                height="56"
                                @error="onAvatarError($event, user)"
                            >
                            <span v-else class="gr__initials" aria-hidden="true">{{ initials(user.name) }}</span>
                            <span class="gr__medal" aria-hidden="true">{{ user.position }}</span>
                        </span>
                        <span class="gr__podium-name">{{ user.name }}<template v-if="user.is_me"> ({{ t.you }})</template></span>
                        <span class="gr__podium-points">{{ user.points }} <small>{{ t.points_short }}</small></span>
                        <span class="gr__podium-step" aria-hidden="true"></span>
                    </li>
                </ol>

                <!-- Lista -->
                <ol v-if="rest.length" class="gr__list" :aria-label="t.list">
                    <li
                        v-for="user in rest"
                        :key="user.user_id"
                        class="gr__row"
                        :class="{ 'gr__row--me': user.is_me }"
                        :data-me="user.is_me ? 'true' : null"
                        :aria-label="rowLabel(user)"
                        :tabindex="user.is_me ? -1 : undefined"
                    >
                        <span class="gr__position" aria-hidden="true">{{ user.position }}</span>
                        <span class="gr__avatar" aria-hidden="true">
                            <img
                                v-if="user.avatar_url"
                                :src="user.avatar_url"
                                alt=""
                                loading="lazy"
                                width="36"
                                height="36"
                                @error="onAvatarError($event, user)"
                            >
                            <span v-else class="gr__initials">{{ initials(user.name) }}</span>
                        </span>
                        <span class="gr__who" aria-hidden="true">
                            <span class="gr__name">{{ user.name }}<template v-if="user.is_me"> ({{ t.you }})</template></span>
                            <span class="gr__stats">{{ answeredLabel(user) }}</span>
                        </span>
                        <span class="gr__points" aria-hidden="true">{{ user.points }} <small>{{ t.points_short }}</small></span>
                    </li>
                </ol>

                <!-- Carga incremental -->
                <div v-if="hasMore" class="gr__more">
                    <button type="button" class="gr__more-btn" :disabled="loadingMore" @click="loadMore">
                        <i :class="loadingMore ? 'fas fa-spinner fa-spin' : 'fas fa-chevron-down'" aria-hidden="true"></i>
                        {{ loadMoreError ? t.retry : t.load_more }}
                    </button>
                </div>

                <!-- Mi situacion respecto al siguiente / lider -->
                <p v-if="gapText && meLoaded && myRowVisible" class="gr__gap">{{ gapText }}</p>
            </template>
        </template>

        <!-- Mi posicion fija encima de la barra inferior cuando mi fila no esta a la vista -->
        <Transition name="gr-sticky">
            <button
                v-if="showStickyMe && me"
                type="button"
                class="gr__sticky"
                :class="{ 'gr__sticky--dark': isDark }"
                :aria-label="`${t.your_position}: ${me.position}. ${gapText}`"
                @click="meLoaded ? scrollToMe() : loadMore()"
            >
                <span class="gr__position">{{ me.position }}</span>
                <span class="gr__who">
                    <span class="gr__name">{{ t.your_position }}</span>
                    <span class="gr__stats">{{ gapText }}</span>
                </span>
                <span class="gr__points">{{ me.points }} <small>{{ t.points_short }}</small></span>
            </button>
        </Transition>
    </section>
</template>
