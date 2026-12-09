<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';

/*
 * Chat del grupo (contrato C11, T72). Isla Vue: tarjeta en la pagina (vista previa + no leidos) y panel casi a
 * pantalla completa que se abre desde ella o desde el boton flotante #chatToggle (cuyo badge pasa a ser unread_count).
 * El chat Blade es el fallback (se retira al cargar). El texto se pinta siempre como texto plano (sin v-html).
 */

interface ChatUser {
    user_id: number;
    name: string;
    avatar_url: string | null;
}

interface ChatMessage {
    id: number;
    text: string;
    created_at: string;
    user: ChatUser | null;
    is_mine: boolean;
    // Solo local: envio optimista
    local_id?: string;
    state?: 'sending' | 'failed';
    error?: string;
}

interface MessagesResponse {
    messages: ChatMessage[];
    has_more: boolean;
    unread_count: number;
    last_read_id: number | null;
    server_time: string;
}

type ErrorKind = 'session' | 'forbidden' | 'network' | 'generic';

const props = defineProps<{
    messagesUrl: string;
    sendUrl: string;
    readUrl: string;
    unreadUrl: string;
    loginUrl: string;
    isDark: boolean;
    locale: string;
    i18n: Record<string, string>;
    toggleSelector?: string;
    badgeSelector?: string;
    onReady?: () => void;
    onFallback?: (show: boolean) => void;
}>();

const t = new Proxy(props.i18n, {
    get: (target, key: string) => target[key] ?? key,
});

const PAGE = 30;
const LIVE_MS = 4000;
const UNREAD_MS = 30000;
const MAX_LEN = 1000;

const status = ref<'loading' | 'ready' | 'error'>('loading');
const errorKind = ref<ErrorKind | null>(null);
const errorMessage = ref('');
const messages = ref<ChatMessage[]>([]);
const hasMore = ref(false);
const loadingOlder = ref(false);
const unread = ref(0);
const open = ref(false);
const draft = ref('');
const newBelow = ref(0);
const announcement = ref('');
const brokenAvatars = ref(new Set<number>());
const viewportHeight = ref<number | null>(null);

const panelEl = ref<HTMLElement | null>(null);
const scrollEl = ref<HTMLElement | null>(null);
const topSentinel = ref<HTMLElement | null>(null);
const inputEl = ref<HTMLTextAreaElement | null>(null);

let liveTimer: number | null = null;
let unreadTimer: number | null = null;
let topObserver: IntersectionObserver | null = null;
let previousFocus: HTMLElement | null = null;
let toggleEl: HTMLElement | null = null;
let localSeq = 0;
let stopped = false;

const enterSends = typeof window !== 'undefined' && !!window.matchMedia?.('(hover: hover) and (pointer: fine)').matches;

const lastRealId = computed(() => {
    for (let i = messages.value.length - 1; i >= 0; i--) {
        if (messages.value[i].id > 0) {
            return messages.value[i].id;
        }
    }
    return 0;
});

const firstRealId = computed(() => messages.value.find((message) => message.id > 0)?.id ?? 0);

const lastMessage = computed(() => {
    for (let i = messages.value.length - 1; i >= 0; i--) {
        if (messages.value[i].id > 0) {
            return messages.value[i];
        }
    }
    return null;
});

// Filas con separadores de dia y cabecera (avatar + nombre) solo al cambiar de autor
const rows = computed(() => {
    const result: Array<
        | { kind: 'day'; key: string; label: string }
        | { kind: 'msg'; key: string; message: ChatMessage; showAuthor: boolean; lastOfGroup: boolean }
    > = [];
    let previousDay = '';
    let previousAuthor: string | null = null;
    messages.value.forEach((message, index) => {
        const day = dayKey(message.created_at);
        if (day !== previousDay) {
            result.push({ kind: 'day', key: `d-${day}`, label: dayLabel(message.created_at) });
            previousDay = day;
            previousAuthor = null;
        }
        const author = message.is_mine ? 'me' : String(message.user?.user_id ?? 'deleted');
        const next = messages.value[index + 1];
        const nextAuthor = next ? (next.is_mine ? 'me' : String(next.user?.user_id ?? 'deleted')) : null;
        const nextSameDay = next ? dayKey(next.created_at) === day : false;
        result.push({
            kind: 'msg',
            key: message.local_id ?? `m-${message.id}`,
            message,
            showAuthor: author !== previousAuthor,
            lastOfGroup: !(nextSameDay && nextAuthor === author),
        });
        previousAuthor = author;
    });
    return result;
});

const remaining = computed(() => MAX_LEN - draft.value.length);

// ---------- Red ----------
class HttpError extends Error {
    constructor(public status: number, public code?: string, public serverMessage?: string) {
        super(`HTTP ${status}`);
    }
}

function csrfToken(): string {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

async function request<T>(url: string, method = 'GET', body?: unknown): Promise<T> {
    let response: Response;
    try {
        response = await fetch(url, {
            method,
            headers: {
                Accept: 'application/json',
                'X-Requested-With': 'XMLHttpRequest',
                ...(method !== 'GET' ? { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrfToken() } : {}),
            },
            credentials: 'same-origin',
            body: body === undefined ? undefined : JSON.stringify(body),
        });
    } catch {
        throw new HttpError(0);
    }
    let json: any = null;
    try {
        json = await response.json();
    } catch {
        json = null;
    }
    if (!response.ok) {
        throw new HttpError(response.status, json?.error, json?.message);
    }
    return json as T;
}

function describeError(error: unknown): { kind: ErrorKind; message: string } {
    const code = error instanceof HttpError ? error.status : 0;
    if (code === 401 || code === 419) {
        return { kind: 'session', message: t.error_session_expired };
    }
    if (code === 403) {
        return { kind: 'forbidden', message: t.error_forbidden };
    }
    if (code === 0) {
        return { kind: 'network', message: t.error_network };
    }
    return { kind: 'generic', message: t.error_generic };
}

function messagesUrl(params: Record<string, string | number>): string {
    const url = new URL(props.messagesUrl, window.location.origin);
    Object.entries(params).forEach(([key, value]) => url.searchParams.set(key, String(value)));
    return url.toString();
}

// ---------- Carga ----------
async function load() {
    status.value = 'loading';
    errorKind.value = null;
    props.onFallback?.(false);
    try {
        const data = await request<MessagesResponse>(messagesUrl({ limit: PAGE }));
        messages.value = data.messages ?? [];
        hasMore.value = !!data.has_more;
        setUnread(data.unread_count ?? 0);
        status.value = 'ready';
        props.onReady?.();
        takeOverToggle();
        startUnreadPolling();
    } catch (error) {
        const described = describeError(error);
        status.value = 'error';
        errorKind.value = described.kind;
        errorMessage.value = described.message;
        props.onFallback?.(described.kind === 'network' || described.kind === 'generic');
    }
}

async function loadOlder() {
    if (loadingOlder.value || !hasMore.value || !firstRealId.value) {
        return;
    }
    loadingOlder.value = true;
    const el = scrollEl.value;
    const previousHeight = el?.scrollHeight ?? 0;
    const previousTop = el?.scrollTop ?? 0;
    try {
        const data = await request<MessagesResponse>(messagesUrl({ limit: PAGE, before_id: firstRealId.value }));
        const known = new Set(messages.value.map((message) => message.id));
        const older = (data.messages ?? []).filter((message) => !known.has(message.id));
        messages.value = [...older, ...messages.value];
        hasMore.value = !!data.has_more && older.length > 0;
        await nextTick();
        // Mantener la posicion visual: compensar la altura anadida arriba
        if (el) {
            el.scrollTop = previousTop + (el.scrollHeight - previousHeight);
        }
    } catch (error) {
        announcement.value = describeError(error).message;
    } finally {
        loadingOlder.value = false;
    }
}

async function fetchNew() {
    if (stopped) {
        return;
    }
    try {
        const data = await request<MessagesResponse>(messagesUrl({ limit: 50, after_id: lastRealId.value }));
        const known = new Set(messages.value.map((message) => message.id));
        const fresh = (data.messages ?? []).filter((message) => !known.has(message.id));
        if (fresh.length > 0) {
            const atBottom = isAtBottom();
            // Un mensaje mio que llega por polling antes que la respuesta del POST sustituye a su copia local
            let current = messages.value;
            fresh.filter((message) => message.is_mine).forEach((message) => {
                const local = current.find((item) => item.state === 'sending' && item.text === message.text);
                if (local) {
                    current = current.filter((item) => item !== local);
                }
            });
            messages.value = [...current, ...fresh];
            const others = fresh.filter((message) => !message.is_mine);
            if (others.length > 0) {
                const last = others[others.length - 1];
                announcement.value = t.new_message_from.replace(':name', last.user?.name ?? t.deleted_user).replace(':text', last.text);
            }
            await nextTick();
            if (atBottom) {
                scrollToBottom();
                markAsRead();
            } else {
                newBelow.value += others.length;
            }
        }
    } catch (error) {
        const described = describeError(error);
        if (described.kind === 'session' || described.kind === 'forbidden') {
            stopAll();
            errorKind.value = described.kind;
            errorMessage.value = described.message;
        }
    }
}

async function refreshUnread() {
    if (stopped || open.value) {
        return;
    }
    try {
        const data = await request<{ unread_count: number }>(props.unreadUrl);
        setUnread(data.unread_count ?? 0);
    } catch (error) {
        const described = describeError(error);
        if (described.kind === 'session' || described.kind === 'forbidden') {
            stopAll();
        }
    }
}

async function markAsRead() {
    const upTo = lastRealId.value;
    if (!upTo) {
        setUnread(0);
        return;
    }
    try {
        const data = await request<{ unread_count: number }>(props.readUrl, 'POST', { up_to_id: upTo });
        setUnread(data.unread_count ?? 0);
    } catch {
        // Silencioso: el contador se corrige en el siguiente refresco
    }
}

// ---------- Enviar ----------
async function sendDraft() {
    const text = draft.value.trim();
    if (!text || text.length > MAX_LEN) {
        return;
    }
    draft.value = '';
    await nextTick();
    autoResize();
    const local: ChatMessage = {
        id: -(++localSeq),
        local_id: `local-${localSeq}`,
        text,
        created_at: new Date().toISOString(),
        user: null,
        is_mine: true,
        state: 'sending',
    };
    messages.value = [...messages.value, local];
    await nextTick();
    scrollToBottom();
    await deliver(local);
    inputEl.value?.focus();
}

async function deliver(local: ChatMessage) {
    updateLocal(local.local_id!, { state: 'sending', error: undefined });
    try {
        const data = await request<{ message: ChatMessage }>(props.sendUrl, 'POST', { message: local.text });
        const saved = data.message;
        // Si el polling ya lo trajo, se quita el local; si no, se sustituye
        if (messages.value.some((message) => message.id === saved.id)) {
            messages.value = messages.value.filter((message) => message.local_id !== local.local_id);
        } else {
            messages.value = messages.value.map((message) => (message.local_id === local.local_id ? { ...saved } : message));
        }
        markAsRead();
    } catch (error) {
        let message = describeError(error).message;
        if (error instanceof HttpError && error.code === 'duplicate') {
            message = t.error_duplicate;
        } else if (error instanceof HttpError && error.status === 429) {
            message = t.error_throttled;
        } else if (error instanceof HttpError && error.status === 422) {
            message = error.serverMessage || t.error_generic;
        }
        const atBottom = isAtBottom(160);
        updateLocal(local.local_id!, { state: 'failed', error: message });
        announcement.value = message;
        if (atBottom) {
            await nextTick();
            scrollToBottom();
        }
    }
}

function updateLocal(localId: string, patch: Partial<ChatMessage>) {
    messages.value = messages.value.map((message) => (message.local_id === localId ? { ...message, ...patch } : message));
}

function discard(message: ChatMessage) {
    messages.value = messages.value.filter((item) => item.local_id !== message.local_id);
}

function onKeydown(event: KeyboardEvent) {
    if (event.key === 'Enter' && !event.shiftKey && enterSends && !event.isComposing) {
        event.preventDefault();
        sendDraft();
    }
}

function autoResize() {
    const el = inputEl.value;
    if (!el) {
        return;
    }
    el.style.height = 'auto';
    el.style.height = `${Math.min(el.scrollHeight, 132)}px`;
}

// ---------- Panel ----------
async function openChat() {
    if (open.value || status.value !== 'ready') {
        return;
    }
    previousFocus = document.activeElement as HTMLElement | null;
    open.value = true;
    newBelow.value = 0;
    document.documentElement.classList.add('pmh-lock');
    document.addEventListener('keydown', onPanelKeydown);
    window.visualViewport?.addEventListener('resize', onViewportResize);
    onViewportResize();
    await nextTick();
    scrollToBottom();
    inputEl.value?.focus({ preventScroll: true });
    observeTop();
    markAsRead();
    fetchNew();
    startLive();
}

function closeChat() {
    if (!open.value) {
        return;
    }
    open.value = false;
    stopLive();
    topObserver?.disconnect();
    document.documentElement.classList.remove('pmh-lock');
    document.removeEventListener('keydown', onPanelKeydown);
    window.visualViewport?.removeEventListener('resize', onViewportResize);
    viewportHeight.value = null;
    // En movil el boton pulsado no siempre recibe el foco: si no habia foco util, se devuelve al boton flotante
    const back = previousFocus && previousFocus !== document.body && document.contains(previousFocus) ? previousFocus : toggleEl;
    back?.focus?.();
    previousFocus = null;
}

function onPanelKeydown(event: KeyboardEvent) {
    if (event.key === 'Escape') {
        event.preventDefault();
        closeChat();
        return;
    }
    if (event.key === 'Tab' && panelEl.value) {
        const items = Array.from(
            panelEl.value.querySelectorAll<HTMLElement>('button:not([disabled]), a[href], textarea:not([disabled]), [tabindex]:not([tabindex="-1"])')
        ).filter((el) => el.offsetParent !== null);
        if (items.length === 0) {
            return;
        }
        const first = items[0];
        const last = items[items.length - 1];
        if (event.shiftKey && document.activeElement === first) {
            event.preventDefault();
            last.focus();
        } else if (!event.shiftKey && document.activeElement === last) {
            event.preventDefault();
            first.focus();
        }
    }
}

// Teclado movil: el panel se ajusta a la altura visible (visualViewport)
function onViewportResize() {
    const vv = window.visualViewport;
    viewportHeight.value = vv ? Math.round(vv.height) : null;
    if (isAtBottom(160)) {
        nextTick(scrollToBottom);
    }
}

function isAtBottom(threshold = 48): boolean {
    const el = scrollEl.value;
    if (!el) {
        return true;
    }
    return el.scrollHeight - el.scrollTop - el.clientHeight <= threshold;
}

function scrollToBottom(smooth = false) {
    const el = scrollEl.value;
    if (!el) {
        return;
    }
    const reduce = window.matchMedia?.('(prefers-reduced-motion: reduce)').matches;
    el.scrollTo({ top: el.scrollHeight, behavior: smooth && !reduce ? 'smooth' : 'auto' });
}

function onScroll() {
    if (newBelow.value > 0 && isAtBottom()) {
        newBelow.value = 0;
        markAsRead();
    }
}

function jumpToNew() {
    scrollToBottom(true);
    newBelow.value = 0;
    markAsRead();
}

function observeTop() {
    if (!('IntersectionObserver' in window) || !scrollEl.value || !topSentinel.value) {
        return;
    }
    topObserver?.disconnect();
    topObserver = new IntersectionObserver(
        (entries) => {
            if (entries.some((entry) => entry.isIntersecting)) {
                loadOlder();
            }
        },
        { root: scrollEl.value, rootMargin: '120px 0px 0px 0px' }
    );
    topObserver.observe(topSentinel.value);
}

// ---------- Timers ----------
function startLive() {
    stopLive();
    liveTimer = window.setInterval(() => {
        if (document.visibilityState === 'visible') {
            fetchNew();
        }
    }, LIVE_MS);
}

function stopLive() {
    if (liveTimer !== null) {
        window.clearInterval(liveTimer);
        liveTimer = null;
    }
}

function startUnreadPolling() {
    if (unreadTimer !== null) {
        return;
    }
    unreadTimer = window.setInterval(() => {
        if (document.visibilityState === 'visible') {
            refreshUnread();
        }
    }, UNREAD_MS);
}

function stopAll() {
    stopped = true;
    stopLive();
    if (unreadTimer !== null) {
        window.clearInterval(unreadTimer);
        unreadTimer = null;
    }
}

function onVisibilityChange() {
    if (document.visibilityState === 'visible' && !stopped) {
        if (open.value) {
            fetchNew();
        } else {
            refreshUnread();
        }
    }
}

// ---------- Boton flotante ----------
function setUnread(count: number) {
    unread.value = Math.max(0, count);
    const badge = props.badgeSelector ? document.querySelector<HTMLElement>(props.badgeSelector) : null;
    if (badge) {
        badge.textContent = unread.value > 99 ? '99+' : String(unread.value);
        badge.style.display = unread.value > 0 ? 'flex' : 'none';
    }
    if (toggleEl) {
        toggleEl.setAttribute('aria-label', unread.value > 0 ? t.open_chat_unread.replace(':count', String(unread.value)) : t.open_chat);
    }
}

function onToggleClick(event: Event) {
    event.preventDefault();
    openChat();
}

function takeOverToggle() {
    toggleEl = props.toggleSelector ? document.querySelector<HTMLElement>(props.toggleSelector) : null;
    // Los manejadores Blade antiguos del boton (scroll a #chatSection, mark-as-read) miran esta marca y no actuan
    (window as any).groupChatIsland = { open: openChat };
    toggleEl?.addEventListener('click', onToggleClick);
    setUnread(unread.value);
}

// ---------- Formato ----------
function dayKey(iso: string): string {
    const date = new Date(iso);
    return `${date.getFullYear()}-${date.getMonth()}-${date.getDate()}`;
}

function dayLabel(iso: string): string {
    const date = new Date(iso);
    const today = new Date();
    const yesterday = new Date();
    yesterday.setDate(today.getDate() - 1);
    if (dayKey(iso) === dayKey(today.toISOString())) {
        return t.today;
    }
    if (dayKey(iso) === dayKey(yesterday.toISOString())) {
        return t.yesterday;
    }
    try {
        return new Intl.DateTimeFormat(props.locale, {
            weekday: 'long',
            day: 'numeric',
            month: 'long',
            ...(date.getFullYear() !== today.getFullYear() ? { year: 'numeric' } : {}),
        }).format(date);
    } catch {
        return date.toDateString();
    }
}

function timeLabel(iso: string): string {
    try {
        return new Intl.DateTimeFormat(props.locale, { hour: '2-digit', minute: '2-digit' }).format(new Date(iso));
    } catch {
        return '';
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

function avatarOk(user: ChatUser | null): boolean {
    return !!user?.avatar_url && !brokenAvatars.value.has(user.user_id);
}

function markBroken(user: ChatUser | null) {
    if (user) {
        brokenAvatars.value = new Set(brokenAvatars.value).add(user.user_id);
    }
}

// Enlaces http(s) como <a> seguros; el resto, texto plano (Vue escapa el texto)
const URL_RE = /(https?:\/\/[^\s<>"']+[^\s<>"'.,;:!?)\]])/gi;

function parts(text: string): Array<{ text: string; href?: string }> {
    const result: Array<{ text: string; href?: string }> = [];
    let last = 0;
    text.replace(URL_RE, (match, _group, offset: number) => {
        if (offset > last) {
            result.push({ text: text.slice(last, offset) });
        }
        try {
            const url = new URL(match);
            if (url.protocol === 'http:' || url.protocol === 'https:') {
                result.push({ text: match, href: url.href });
            } else {
                result.push({ text: match });
            }
        } catch {
            result.push({ text: match });
        }
        last = offset + match.length;
        return match;
    });
    if (last < text.length) {
        result.push({ text: text.slice(last) });
    }
    return result;
}

function previewText(): string {
    const message = lastMessage.value;
    if (!message) {
        return t.empty;
    }
    const who = message.is_mine ? t.you : message.user?.name ?? t.deleted_user;
    return `${who}: ${message.text}`;
}

function reloadPage() {
    window.location.reload();
}

watch(open, (value) => {
    if (!value) {
        newBelow.value = 0;
    }
});

onMounted(() => {
    document.addEventListener('visibilitychange', onVisibilityChange);
    load();
});

onBeforeUnmount(() => {
    stopAll();
    topObserver?.disconnect();
    toggleEl?.removeEventListener('click', onToggleClick);
    document.removeEventListener('visibilitychange', onVisibilityChange);
    document.removeEventListener('keydown', onPanelKeydown);
    window.visualViewport?.removeEventListener('resize', onViewportResize);
    document.documentElement.classList.remove('pmh-lock');
});
</script>

<template>
    <section class="gc" :class="{ 'gc--dark': isDark }" :aria-label="t.title">
        <p class="gr__sr" aria-live="polite">{{ announcement }}</p>

        <!-- Tarjeta en la pagina -->
        <div v-if="status === 'loading'" class="gc-card gc-card--loading" aria-hidden="true">
            <span class="gc-sk gc-sk--title"></span>
            <span class="gc-sk gc-sk--line"></span>
        </div>

        <div v-else-if="status === 'error'" class="gc-card gc-card--error" role="alert">
            <i class="fas" :class="errorKind === 'forbidden' ? 'fa-lock' : errorKind === 'session' ? 'fa-user-clock' : 'fa-triangle-exclamation'" aria-hidden="true"></i>
            <span>{{ errorMessage }}</span>
            <template v-if="errorKind === 'session'">
                <button type="button" class="pml__action" @click="reloadPage">{{ t.reload }}</button>
                <a class="pml__action" :href="loginUrl">{{ t.login }}</a>
            </template>
            <button v-else-if="errorKind !== 'forbidden'" type="button" class="pml__action" @click="load">{{ t.retry }}</button>
        </div>

        <button v-else type="button" class="gc-card" :aria-label="unread > 0 ? t.open_chat_unread.replace(':count', String(unread)) : t.open_chat" @click="openChat">
            <span class="gc-card__icon" aria-hidden="true"><i class="fas fa-comments"></i></span>
            <span class="gc-card__body">
                <span class="gc-card__title">{{ t.title }}</span>
                <span class="gc-card__preview">{{ previewText() }}</span>
            </span>
            <span v-if="unread > 0" class="gc-card__badge" aria-hidden="true">{{ unread > 99 ? '99+' : unread }}</span>
            <i class="fas fa-chevron-right gc-card__chevron" aria-hidden="true"></i>
        </button>

        <!-- Panel -->
        <Teleport to="body">
            <Transition name="pmh-fade">
                <div v-if="open" class="gc-overlay" :class="{ 'gc--dark': isDark }" @click.self="closeChat">
                    <Transition name="pmh-sheet" appear>
                        <div
                            ref="panelEl"
                            class="gc-panel"
                            role="dialog"
                            aria-modal="true"
                            aria-labelledby="gc-title"
                            :style="viewportHeight ? { '--gc-vh': `${viewportHeight}px` } : undefined"
                        >
                            <header class="gc-panel__header">
                                <span class="gc-panel__icon" aria-hidden="true"><i class="fas fa-comments"></i></span>
                                <h2 id="gc-title" class="gc-panel__title">{{ t.title }}</h2>
                                <button type="button" class="pmh__close" :aria-label="t.close" @click="closeChat">
                                    <i class="fas fa-xmark" aria-hidden="true"></i>
                                </button>
                            </header>

                            <div ref="scrollEl" class="gc-scroll" @scroll.passive="onScroll">
                                <div ref="topSentinel" class="gc-sentinel" aria-hidden="true"></div>
                                <p v-if="loadingOlder" class="gc-older" role="status">{{ t.loading_older }}</p>
                                <p v-else-if="!hasMore && messages.length" class="gc-older">{{ t.start_of_chat }}</p>

                                <div v-if="messages.length === 0" class="gc-empty">
                                    <span aria-hidden="true"><i class="fas fa-comments"></i></span>
                                    <p>{{ t.empty_long }}</p>
                                </div>

                                <ol class="gc-list" :aria-label="t.messages">
                                    <template v-for="row in rows" :key="row.key">
                                        <li v-if="row.kind === 'day'" class="gc-day"><span>{{ row.label }}</span></li>
                                        <li
                                            v-else
                                            class="gc-msg"
                                            :class="{
                                                'gc-msg--mine': row.message.is_mine,
                                                'gc-msg--first': row.showAuthor,
                                                'gc-msg--last': row.lastOfGroup,
                                                'gc-msg--failed': row.message.state === 'failed',
                                            }"
                                        >
                                            <span v-if="!row.message.is_mine" class="gc-msg__avatar" aria-hidden="true">
                                                <template v-if="row.showAuthor">
                                                    <img v-if="avatarOk(row.message.user)" :src="row.message.user!.avatar_url!" alt="" loading="lazy" @error="markBroken(row.message.user)">
                                                    <span v-else>{{ initials(row.message.user?.name ?? '?') }}</span>
                                                </template>
                                            </span>
                                            <div class="gc-msg__bubble">
                                                <span v-if="row.showAuthor && !row.message.is_mine" class="gc-msg__name">{{ row.message.user?.name ?? t.deleted_user }}</span>
                                                <span class="gr__sr" v-else-if="row.message.is_mine">{{ t.you }}:</span>
                                                <p class="gc-msg__text"><template v-for="(part, index) in parts(row.message.text)" :key="index"><a v-if="part.href" :href="part.href" target="_blank" rel="noopener noreferrer nofollow ugc">{{ part.text }}</a><template v-else>{{ part.text }}</template></template></p>
                                                <span class="gc-msg__meta">
                                                    <template v-if="row.message.state === 'sending'">
                                                        <i class="far fa-clock" aria-hidden="true"></i> {{ t.sending }}
                                                    </template>
                                                    <template v-else-if="row.message.state === 'failed'">
                                                        <i class="fas fa-circle-exclamation" aria-hidden="true"></i> {{ row.message.error || t.not_sent }}
                                                    </template>
                                                    <time v-else :datetime="row.message.created_at">{{ timeLabel(row.message.created_at) }}</time>
                                                </span>
                                                <span v-if="row.message.state === 'failed'" class="gc-msg__retry">
                                                    <button type="button" class="pmd-link" @click="deliver(row.message)">{{ t.retry }}</button>
                                                    <button type="button" class="pmd-link pmd-link--danger" @click="discard(row.message)">{{ t.discard }}</button>
                                                </span>
                                            </div>
                                        </li>
                                    </template>
                                </ol>
                            </div>

                            <button v-if="newBelow > 0" type="button" class="gc-new" @click="jumpToNew">
                                <i class="fas fa-arrow-down" aria-hidden="true"></i>
                                {{ newBelow === 1 ? t.new_one : t.new_many.replace(':count', String(newBelow)) }}
                            </button>

                            <p v-if="errorKind === 'session' || errorKind === 'forbidden'" class="gc-panel__error" role="alert">
                                {{ errorMessage }}
                                <button v-if="errorKind === 'session'" type="button" class="pmd-link" @click="reloadPage">{{ t.reload }}</button>
                            </p>

                            <form class="gc-composer" @submit.prevent="sendDraft">
                                <label for="gc-input" class="gr__sr">{{ t.type_message }}</label>
                                <textarea
                                    id="gc-input"
                                    ref="inputEl"
                                    v-model="draft"
                                    class="gc-composer__input"
                                    rows="1"
                                    :maxlength="MAX_LEN"
                                    :placeholder="t.type_message"
                                    :aria-describedby="enterSends ? 'gc-hint' : undefined"
                                    enterkeyhint="send"
                                    @input="autoResize"
                                    @keydown="onKeydown"
                                ></textarea>
                                <span v-if="enterSends" id="gc-hint" class="gr__sr">{{ t.enter_hint }}</span>
                                <span v-if="remaining < 100" class="gc-composer__count" :class="{ 'is-over': remaining < 0 }" aria-live="polite">{{ remaining }}</span>
                                <button type="submit" class="gc-composer__send" :disabled="!draft.trim() || remaining < 0" :aria-label="t.send">
                                    <i class="fas fa-paper-plane" aria-hidden="true"></i>
                                </button>
                            </form>
                        </div>
                    </Transition>
                </div>
            </Transition>
        </Teleport>
    </section>
</template>
