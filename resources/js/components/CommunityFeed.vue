<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import { usePreMatchCover } from './usePreMatchCover';

/*
 * Comunidad (contrato C14, T83): muro con una publicacion fijada ("Proximo directo") y el feed.
 * El contenido vive fuera (YouTube/TikTok/Instagram): aqui solo se embebe a partir de {provider, video_id},
 * nunca HTML guardado. Los iframes se cargan bajo demanda (miniatura hasta tocar).
 * Enlaces externos con rel="noopener noreferrer"; en la app (Capacitor) se abren en el navegador del sistema.
 */

type Embed = { provider: 'youtube' | 'tiktok' | 'instagram'; video_id: string | null; url: string; thumbnail_url: string | null };
type Post = {
    id: number;
    type: 'announcement' | 'live' | 'clip' | 'repost';
    title: string;
    body: string | null;
    image_url: string | null;
    embed: Embed | null;
    source: { name: string; url: string } | null;
    live_starts_at: string | null;
    published_at: string;
    likes_count: number;
    liked_by_me: boolean;
    reminder_set: boolean;
};
type FeedResponse = { pinned: Post | null; posts: Post[]; has_more: boolean; server_time: string };
type ErrorKind = 'session' | 'network' | 'generic';

const props = defineProps<{
    dataUrl: string;
    likeUrlTemplate: string;
    remindUrlTemplate: string;
    loginUrl: string;
    isDark: boolean;
    coverUrl?: string;
    locale: string;
    i18n: Record<string, string>;
    onReady?: () => void;
    onFallback?: (show: boolean) => void;
}>();

// T92: portada de la cabecera (se precarga; si falla queda el degradado de marca)
const { coverReady, coverStyle } = usePreMatchCover(() => props.coverUrl);

const t = new Proxy(props.i18n, {
    get: (target, key: string) => target[key] ?? key,
});

const PAGE_SIZE = 20;
const LIVE_WINDOW_MS = 4 * 60 * 60 * 1000; // "En directo" hasta 4 h despues de empezar
const PROVIDER_NAMES: Record<Embed['provider'], string> = { youtube: 'YouTube', tiktok: 'TikTok', instagram: 'Instagram' };

const status = ref<'loading' | 'ready' | 'error'>('loading');
const errorKind = ref<ErrorKind>('generic');
const errorMessage = ref('');
const pinned = ref<Post | null>(null);
const posts = ref<Post[]>([]);
const hasMore = ref(false);
const loadingMore = ref(false);
const moreError = ref(false);
const announcement = ref('');

const clockOffset = ref(0); // server - cliente
const nowMs = ref(Date.now());
let ticker: number | undefined;

const playing = reactive<Record<number, boolean>>({});
const brokenImages = reactive<Record<string, boolean>>({});
const likePending = reactive<Record<number, boolean>>({});
const remindPending = reactive<Record<number, boolean>>({});

const sentinel = ref<HTMLElement | null>(null);
let observer: IntersectionObserver | null = null;

const relativeFormat = new Intl.RelativeTimeFormat(props.locale || 'es', { numeric: 'auto' });
const dateFormat = new Intl.DateTimeFormat(props.locale || 'es', { weekday: 'short', day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit' });
const numberFormat = new Intl.NumberFormat(props.locale || 'es');

const isNative = (): boolean => {
    const capacitor = (window as any).Capacitor;
    return !!capacitor?.isNativePlatform?.();
};

// --- Utilidades ---
function csrfToken(): string {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

class HttpError extends Error {
    constructor(
        public status: number,
        public body: any
    ) {
        super(`HTTP ${status}`);
    }
}

async function request(url: string, init: RequestInit = {}): Promise<any> {
    let response: Response;
    try {
        response = await fetch(url, {
            credentials: 'same-origin',
            ...init,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(init.method && init.method !== 'GET' ? { 'X-CSRF-TOKEN': csrfToken() } : {}),
                ...(init.headers ?? {}),
            },
        });
    } catch {
        throw new HttpError(0, null);
    }
    let body: any = null;
    try {
        body = await response.json();
    } catch {
        body = null;
    }
    if (!response.ok) {
        throw new HttpError(response.status, body);
    }
    return body;
}

function describe(error: unknown): { kind: ErrorKind; message: string } {
    const code = error instanceof HttpError ? error.status : -1;
    if (code === 401 || code === 419) {
        return { kind: 'session', message: t.error_session_expired };
    }
    if (code === 0) {
        return { kind: 'network', message: t.error_network };
    }
    return { kind: 'generic', message: t.error_generic };
}

function timeAgo(iso: string): string {
    const diff = (new Date(iso).getTime() - nowMs.value) / 1000;
    const abs = Math.abs(diff);
    if (abs < 60) {
        return t.just_now;
    }
    const units: [Intl.RelativeTimeFormatUnit, number][] = [
        ['minute', 60],
        ['hour', 3600],
        ['day', 86400],
        ['week', 604800],
    ];
    let unit: Intl.RelativeTimeFormatUnit = 'minute';
    let value = diff / 60;
    for (const [name, seconds] of units) {
        if (abs >= seconds) {
            unit = name;
            value = diff / seconds;
        }
    }
    if (abs >= 2592000) {
        return dateFormat.format(new Date(iso));
    }
    return relativeFormat.format(Math.round(value), unit);
}

function providerName(embed: Embed | null, url?: string): string {
    if (embed) {
        return PROVIDER_NAMES[embed.provider];
    }
    if (url && /tiktok\.com/i.test(url)) {
        return 'TikTok';
    }
    if (url && /(youtube\.com|youtu\.be)/i.test(url)) {
        return 'YouTube';
    }
    if (url && /instagram\.com/i.test(url)) {
        return 'Instagram';
    }
    return '';
}

function providerIcon(provider: Embed['provider'] | ''): string {
    return provider === 'tiktok' ? 'fa-tiktok' : provider === 'instagram' ? 'fa-instagram' : 'fa-youtube';
}

// Solo https (los datos ya vienen validados por el backend; doble comprobacion por si acaso)
function safeUrl(url: string | null | undefined): string | null {
    if (!url) {
        return null;
    }
    try {
        const parsed = new URL(url);
        return parsed.protocol === 'https:' ? parsed.href : null;
    } catch {
        return null;
    }
}

function embedSrc(embed: Embed): string | null {
    const id = embed.video_id ? encodeURIComponent(embed.video_id) : null;
    if (!id) {
        return null;
    }
    switch (embed.provider) {
        case 'youtube':
            return `https://www.youtube-nocookie.com/embed/${id}?autoplay=1&rel=0&playsinline=1&modestbranding=1`;
        case 'tiktok':
            return `https://www.tiktok.com/embed/v2/${id}`;
        case 'instagram':
            return `https://www.instagram.com/p/${id}/embed`;
        default:
            return null;
    }
}

function openExternal(event: MouseEvent, url: string | null) {
    if (!url || !isNative()) {
        return; // en web: target=_blank + rel
    }
    event.preventDefault();
    import('@capacitor/browser')
        .then(({ Browser }) => Browser.open({ url }))
        .catch(() => window.open(url, '_blank', 'noopener,noreferrer'));
}

// --- Directo ---
function liveState(post: Post): 'upcoming' | 'live' | 'ended' | null {
    if (post.type !== 'live' || !post.live_starts_at) {
        return null;
    }
    const start = new Date(post.live_starts_at).getTime();
    const now = nowMs.value + clockOffset.value;
    if (now < start) {
        return 'upcoming';
    }
    return now - start < LIVE_WINDOW_MS ? 'live' : 'ended';
}

function countdownParts(post: Post): { value: string; label: string }[] {
    if (!post.live_starts_at) {
        return [];
    }
    let rest = Math.max(0, Math.floor((new Date(post.live_starts_at).getTime() - (nowMs.value + clockOffset.value)) / 1000));
    const days = Math.floor(rest / 86400);
    rest -= days * 86400;
    const hours = Math.floor(rest / 3600);
    rest -= hours * 3600;
    const minutes = Math.floor(rest / 60);
    const seconds = rest - minutes * 60;
    const pad = (n: number) => String(n).padStart(2, '0');
    const parts = [
        { value: pad(hours), label: t.unit_hours },
        { value: pad(minutes), label: t.unit_minutes },
        { value: pad(seconds), label: t.unit_seconds },
    ];
    return days > 0 ? [{ value: String(days), label: t.unit_days }, ...parts] : parts;
}

function countdownLabel(post: Post): string {
    return countdownParts(post)
        .map((part) => `${part.value} ${part.label}`)
        .join(' ');
}

function liveLink(post: Post): string | null {
    return safeUrl(post.source?.url) ?? safeUrl(post.embed?.url);
}

const hasUpcomingLive = computed(() => [pinned.value, ...posts.value].some((post) => post && liveState(post) === 'upcoming'));

watch(
    hasUpcomingLive,
    (needed) => {
        window.clearInterval(ticker);
        // Cuenta atras: cada segundo solo si hay un directo por empezar; si no, cada minuto (tiempos relativos)
        ticker = window.setInterval(
            () => {
                if (document.visibilityState === 'visible') {
                    nowMs.value = Date.now();
                }
            },
            needed ? 1000 : 60000
        );
    },
    { immediate: true }
);

// --- Carga ---
async function load() {
    status.value = 'loading';
    props.onFallback?.(false);
    try {
        const body: FeedResponse = await request(`${props.dataUrl}?limit=${PAGE_SIZE}`);
        applyServerTime(body.server_time);
        pinned.value = body.pinned;
        posts.value = body.posts;
        hasMore.value = body.has_more;
        status.value = 'ready';
        props.onReady?.();
        await nextTick();
        observeSentinel();
    } catch (error) {
        const described = describe(error);
        errorKind.value = described.kind;
        errorMessage.value = described.message;
        status.value = 'error';
    }
}

async function loadMore() {
    if (!hasMore.value || loadingMore.value || posts.value.length === 0) {
        return;
    }
    loadingMore.value = true;
    moreError.value = false;
    try {
        const last = posts.value[posts.value.length - 1];
        const body: FeedResponse = await request(`${props.dataUrl}?limit=${PAGE_SIZE}&before_id=${last.id}`);
        applyServerTime(body.server_time);
        const known = new Set(posts.value.map((post) => post.id));
        posts.value.push(...body.posts.filter((post) => !known.has(post.id) && post.id !== pinned.value?.id));
        hasMore.value = body.has_more;
    } catch {
        moreError.value = true;
    } finally {
        loadingMore.value = false;
    }
}

function applyServerTime(serverTime: string | undefined) {
    const server = serverTime ? new Date(serverTime).getTime() : NaN;
    if (!Number.isNaN(server)) {
        clockOffset.value = server - Date.now();
    }
    nowMs.value = Date.now();
}

function observeSentinel() {
    observer?.disconnect();
    if (!sentinel.value || !('IntersectionObserver' in window)) {
        return;
    }
    observer = new IntersectionObserver(
        (entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                loadMore();
            }
        },
        { rootMargin: '400px 0px' }
    );
    observer.observe(sentinel.value);
}

// --- Me gusta (optimista) ---
async function toggleLike(post: Post) {
    if (likePending[post.id]) {
        return;
    }
    const before = { liked: post.liked_by_me, count: post.likes_count };
    post.liked_by_me = !before.liked;
    post.likes_count = Math.max(0, before.count + (post.liked_by_me ? 1 : -1));
    likePending[post.id] = true;
    try {
        const body = await request(props.likeUrlTemplate.replace('{id}', String(post.id)), { method: 'POST' });
        post.liked_by_me = !!body?.liked;
        post.likes_count = Number(body?.likes_count ?? post.likes_count);
    } catch (error) {
        post.liked_by_me = before.liked;
        post.likes_count = before.count;
        const described = describe(error);
        window.showErrorToast?.(described.kind === 'generic' ? t.error_action : described.message);
    } finally {
        likePending[post.id] = false;
    }
}

// --- Recordarme (optimista) ---
async function toggleReminder(post: Post) {
    if (remindPending[post.id]) {
        return;
    }
    const before = post.reminder_set;
    post.reminder_set = !before;
    remindPending[post.id] = true;
    try {
        const body = await request(props.remindUrlTemplate.replace('{id}', String(post.id)), { method: 'POST' });
        post.reminder_set = !!body?.reminder_set;
        const message = post.reminder_set ? t.reminder_on_toast : t.reminder_off_toast;
        announcement.value = message;
        window.showSuccessToast?.(message);
    } catch (error) {
        post.reminder_set = before;
        if (error instanceof HttpError && error.status === 422 && error.body?.error === 'not_live') {
            window.showErrorToast?.(t.reminder_not_live);
        } else {
            const described = describe(error);
            window.showErrorToast?.(described.kind === 'generic' ? t.error_action : described.message);
        }
    } finally {
        remindPending[post.id] = false;
    }
}

function play(post: Post) {
    playing[post.id] = true;
    nextTick(() => {
        document.getElementById(`cm-player-${post.id}`)?.focus();
    });
}

function reloadPage() {
    window.location.reload();
}

function likeLabel(post: Post): string {
    return `${post.liked_by_me ? t.unlike : t.like} (${t.likes_count.replace(':count', numberFormat.format(post.likes_count))})`;
}

onMounted(load);

onBeforeUnmount(() => {
    window.clearInterval(ticker);
    observer?.disconnect();
});

declare global {
    interface Window {
        showSuccessToast?: (message: string, duration?: number) => void;
        showErrorToast?: (message: string, duration?: number) => void;
    }
}
</script>

<template>
    <section class="cm" :class="{ 'cm--dark': isDark }" :aria-busy="status === 'loading' ? 'true' : 'false'" :aria-label="t.title">
        <p class="gr__sr" aria-live="polite">{{ announcement }}</p>

        <header class="cm__head" :class="{ 'cm__head--image': coverReady }" :style="coverStyle">
            <h1 class="cm__title">{{ t.heading }}</h1>
            <p class="cm__subtitle">{{ t.subtitle }}</p>
        </header>

        <!-- Cargando -->
        <div v-if="status === 'loading'" class="cm__skeleton" aria-hidden="true">
            <span class="cm__sk cm__sk--pinned"></span>
            <span v-for="n in 3" :key="n" class="cm__sk"></span>
        </div>

        <!-- Error -->
        <div v-else-if="status === 'error'" class="cm__notice" role="alert">
            <i class="fas" :class="errorKind === 'session' ? 'fa-user-clock' : 'fa-triangle-exclamation'" aria-hidden="true"></i>
            <span>{{ errorMessage }}</span>
            <template v-if="errorKind === 'session'">
                <button type="button" class="cm__chip-btn" @click="reloadPage">{{ t.reload }}</button>
                <a class="cm__chip-btn" :href="loginUrl">{{ t.login }}</a>
            </template>
            <button v-else type="button" class="cm__chip-btn" @click="load">{{ t.retry }}</button>
        </div>

        <template v-else>
            <!-- Vacio -->
            <div v-if="!pinned && posts.length === 0" class="cm__empty">
                <span class="cm__empty-icon" aria-hidden="true"><i class="fas fa-people-group"></i></span>
                <p>{{ t.empty }}</p>
            </div>

            <ul v-else class="cm__list">
                <li v-for="post in (pinned ? [pinned, ...posts] : posts)" :key="post.id">
                    <article
                        class="cm-card"
                        :class="[`cm-card--${post.type}`, { 'cm-card--pinned': post.id === pinned?.id, 'cm-card--onair': liveState(post) === 'live' }]"
                        :aria-labelledby="`cm-title-${post.id}`"
                    >
                        <!-- Cabecera de la tarjeta -->
                        <div class="cm-card__meta">
                            <span v-if="post.id === pinned?.id" class="cm-tag cm-tag--pinned"><i class="fas fa-thumbtack" aria-hidden="true"></i> {{ t.pinned }}</span>
                            <span v-if="liveState(post) === 'live'" class="cm-tag cm-tag--live"><span class="cm-dot" aria-hidden="true"></span> {{ t.live_now }}</span>
                            <span v-else-if="post.type === 'live'" class="cm-tag cm-tag--type"><i class="fas fa-tower-broadcast" aria-hidden="true"></i> {{ liveState(post) === 'ended' ? t.live_ended : t.next_live }}</span>
                            <span v-else class="cm-tag cm-tag--type">
                                <i class="fas" :class="post.type === 'clip' ? 'fa-film' : post.type === 'repost' ? 'fa-retweet' : 'fa-bullhorn'" aria-hidden="true"></i>
                                {{ t[`type_${post.type}`] }}
                            </span>
                            <time class="cm-card__time" :datetime="post.published_at">{{ timeAgo(post.published_at) }}</time>
                        </div>

                        <h2 :id="`cm-title-${post.id}`" class="cm-card__title">{{ post.title }}</h2>

                        <!-- Directo: cuenta atras / en directo -->
                        <div v-if="post.type === 'live' && post.live_starts_at" class="cm-live">
                            <template v-if="liveState(post) === 'upcoming'">
                                <p class="cm-live__when">
                                    <i class="fas fa-calendar-day" aria-hidden="true"></i>
                                    {{ dateFormat.format(new Date(post.live_starts_at)) }}
                                </p>
                                <div class="cm-live__countdown" role="timer" :aria-label="`${t.starts_in} ${countdownLabel(post)}`">
                                    <span class="cm-live__countdown-label" aria-hidden="true">{{ t.starts_in }}</span>
                                    <span class="cm-live__units" aria-hidden="true">
                                        <span v-for="(part, index) in countdownParts(post)" :key="index" class="cm-live__unit">
                                            <strong>{{ part.value }}</strong>
                                            <small>{{ part.label }}</small>
                                        </span>
                                    </span>
                                </div>
                            </template>
                            <p v-else-if="liveState(post) === 'live'" class="cm-live__now">{{ t.live_now_text }}</p>
                        </div>

                        <p v-if="post.body" class="cm-card__body">{{ post.body }}</p>

                        <!-- Imagen -->
                        <img
                            v-if="post.image_url && !brokenImages[`i-${post.id}`] && !(post.embed && post.type === 'clip')"
                            class="cm-card__image"
                            :src="post.image_url"
                            alt=""
                            loading="lazy"
                            @error="brokenImages[`i-${post.id}`] = true"
                        >

                        <!-- Video embebido (bajo demanda) -->
                        <div v-if="post.embed && embedSrc(post.embed) && post.type !== 'live'" class="cm-embed" :class="`cm-embed--${post.embed.provider}`">
                            <iframe
                                v-if="playing[post.id]"
                                :id="`cm-player-${post.id}`"
                                class="cm-embed__frame"
                                :src="embedSrc(post.embed)!"
                                :title="t.video_title.replace(':title', post.title)"
                                loading="lazy"
                                allow="autoplay; encrypted-media; picture-in-picture; fullscreen"
                                allowfullscreen
                                referrerpolicy="strict-origin-when-cross-origin"
                            ></iframe>
                            <button
                                v-else
                                type="button"
                                class="cm-embed__poster"
                                :aria-label="`${t.play_video}: ${post.title} (${providerName(post.embed)})`"
                                @click="play(post)"
                            >
                                <img
                                    v-if="(post.embed.thumbnail_url || post.image_url) && !brokenImages[`t-${post.id}`]"
                                    :src="(post.embed.thumbnail_url || post.image_url)!"
                                    alt=""
                                    loading="lazy"
                                    @error="brokenImages[`t-${post.id}`] = true"
                                >
                                <span v-else class="cm-embed__brand" aria-hidden="true"><i class="fab" :class="providerIcon(post.embed.provider)"></i></span>
                                <span class="cm-embed__play" aria-hidden="true"><i class="fas fa-play"></i></span>
                                <span class="cm-embed__provider" aria-hidden="true"><i class="fab" :class="providerIcon(post.embed.provider)"></i> {{ providerName(post.embed) }}</span>
                            </button>
                        </div>

                        <!-- Credito del repost -->
                        <p v-if="post.source && safeUrl(post.source.url)" class="cm-card__source">
                            {{ t.via }}
                            <a :href="safeUrl(post.source.url)!" target="_blank" rel="noopener noreferrer" @click="openExternal($event, safeUrl(post.source.url))">
                                {{ post.source.name.startsWith('@') ? post.source.name : `@${post.source.name}` }}
                                <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i>
                            </a>
                        </p>

                        <!-- Acciones -->
                        <div class="cm-card__actions">
                            <button
                                type="button"
                                class="cm-like"
                                :class="{ 'is-on': post.liked_by_me }"
                                :aria-pressed="post.liked_by_me ? 'true' : 'false'"
                                :aria-label="likeLabel(post)"
                                @click="toggleLike(post)"
                            >
                                <i :class="post.liked_by_me ? 'fas fa-heart' : 'far fa-heart'" aria-hidden="true"></i>
                                <span aria-hidden="true">{{ numberFormat.format(post.likes_count) }}</span>
                            </button>

                            <template v-if="post.type === 'live'">
                                <button
                                    v-if="liveState(post) === 'upcoming'"
                                    type="button"
                                    class="cm-btn"
                                    :class="post.reminder_set ? 'cm-btn--on' : 'cm-btn--outline'"
                                    :aria-pressed="post.reminder_set ? 'true' : 'false'"
                                    :disabled="remindPending[post.id]"
                                    @click="toggleReminder(post)"
                                >
                                    <i class="fas" :class="post.reminder_set ? 'fa-circle-check' : 'fa-bell'" aria-hidden="true"></i>
                                    {{ post.reminder_set ? t.reminder_on : t.remind_me }}
                                </button>
                                <a
                                    v-if="liveLink(post)"
                                    class="cm-btn"
                                    :class="liveState(post) === 'live' ? 'cm-btn--live' : 'cm-btn--primary'"
                                    :href="liveLink(post)!"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    @click="openExternal($event, liveLink(post))"
                                >
                                    <i class="fab" :class="providerName(post.embed, liveLink(post)!) === 'TikTok' ? 'fa-tiktok' : providerName(post.embed, liveLink(post)!) === 'Instagram' ? 'fa-instagram' : 'fa-youtube'" aria-hidden="true"></i>
                                    {{ providerName(post.embed, liveLink(post)!) ? t.watch_on.replace(':provider', providerName(post.embed, liveLink(post)!)) : t.watch_live }}
                                </a>
                            </template>
                            <a
                                v-else-if="post.embed && safeUrl(post.embed.url)"
                                class="cm-link"
                                :href="safeUrl(post.embed.url)!"
                                target="_blank"
                                rel="noopener noreferrer"
                                @click="openExternal($event, safeUrl(post.embed.url))"
                            >
                                {{ t.open_on.replace(':provider', providerName(post.embed)) }}
                                <i class="fas fa-arrow-up-right-from-square" aria-hidden="true"></i>
                            </a>
                        </div>
                    </article>
                </li>
            </ul>

            <!-- Scroll infinito -->
            <div ref="sentinel" class="cm__sentinel" aria-hidden="true"></div>
            <p v-if="loadingMore" class="cm__more" role="status"><i class="fas fa-spinner fa-spin" aria-hidden="true"></i> {{ t.loading_more }}</p>
            <p v-else-if="moreError" class="cm__more">
                {{ t.error_network }}
                <button type="button" class="cm__chip-btn" @click="loadMore">{{ t.retry }}</button>
            </p>
            <button v-else-if="hasMore" type="button" class="cm__chip-btn cm__more-btn" @click="loadMore">{{ t.load_more }}</button>
            <p v-else-if="posts.length > 0" class="cm__end">{{ t.end }}</p>
        </template>
    </section>
</template>
