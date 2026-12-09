<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, reactive, ref, watch } from 'vue';
import PmSheet from './PmSheet.vue';

/*
 * Perfil (contrato C13, T80): isla Vue mobile-first con el estilo de T76.
 * Lee GET /profile/data, guarda con PUT /profile (JSON; multipart si hay foto, via POST + _method=PUT),
 * borra con DELETE /profile (confirmacion escribiendo DELETE, dos pasos como el Blade) y ofrece
 * "Vincular Google" a las cuentas solo nombre (C12). El formulario Blade de dentro es el fallback.
 */

type ProfileUser = {
    id: number;
    name: string;
    unique_id: string;
    avatar_url: string | null;
    email: string | null;
    timezone: string;
    theme_mode: 'light' | 'dark';
    favorite_competition_id: number | null;
    favorite_club_id: number | null;
    favorite_national_team_id: number | null;
};

type ProfileData = {
    user: ProfileUser;
    account: { type: 'google' | 'name'; google_email: string | null; can_link_google: boolean; devices_count: number };
    stats: { groups_count: number; predictions_answered: number; predictions_correct: number; accuracy_pct: number | null; total_points: number };
    options: { competitions: { id: number; name: string }[]; national_teams: { id: number; name: string; crest_url?: string | null }[] };
    links: { clubs_url_template: string; google_link_url: string | null };
};

type ErrorKind = 'session' | 'network' | 'generic';
type GoogleResult = 'linked' | 'already_used' | 'already_linked' | 'expired' | 'failed';

const props = defineProps<{
    dataUrl: string;
    updateUrl: string;
    deleteUrl: string;
    loginUrl: string;
    isDark: boolean;
    locale: string;
    i18n: Record<string, string>;
    onReady?: () => void;
    onFallback?: (show: boolean) => void;
}>();

const t = new Proxy(props.i18n, {
    get: (target, key: string) => target[key] ?? key,
});

const MAX_AVATAR_BYTES = 100 * 1024 * 1024; // = max:102400 (KB) de ProfileUpdateRequest
const AVATAR_SIZE = 512;

const status = ref<'loading' | 'ready' | 'error'>('loading');
const errorKind = ref<ErrorKind>('generic');
const errorMessage = ref('');
const data = ref<ProfileData | null>(null);
const announcement = ref('');

// Formulario
const form = reactive({
    name: '',
    email: '',
    favorite_competition_id: '' as string,
    favorite_club_id: '' as string,
    favorite_national_team_id: '' as string,
});
const fieldErrors = ref<Record<string, string>>({});
const saving = ref(false);
const formError = ref('');

// Foto
const fileInput = ref<HTMLInputElement | null>(null);
const avatarBlob = ref<Blob | null>(null);
const avatarPreview = ref<string | null>(null);
const avatarBroken = ref(false);

// Clubes segun competicion
const clubs = ref<{ id: number; name: string }[]>([]);
const clubsState = ref<'idle' | 'loading' | 'ready' | 'error'>('idle');
let clubsRequest = 0;

// Copiar ID
const copied = ref(false);
let copiedTimer: number | undefined;

// Resultado de vincular Google (?google=...)
const googleResult = ref<GoogleResult | null>(null);

// Borrar cuenta
const deleteOpen = ref(false);
const deleteStep = ref<1 | 2>(1);
const deleteText = ref('');
const deleting = ref(false);
const deleteError = ref('');

const platform = (window as any).OffsidePlatform;
const isIOS = !!platform?.isIOS?.();
const isNative = !!platform?.isNative?.();

const user = computed(() => data.value?.user ?? null);
const account = computed(() => data.value?.account ?? null);
const isNameAccount = computed(() => account.value?.type === 'name');
const showEmailField = computed(() => !!user.value && user.value.email !== null);
const canLinkHere = computed(
    () => isNameAccount.value && !!account.value?.can_link_google && !!data.value?.links.google_link_url && !isIOS && !isNative
);
const webHost = window.location.host;

const avatarSrc = computed(() => avatarPreview.value ?? (avatarBroken.value ? null : user.value?.avatar_url ?? null));

const dirty = computed(() => {
    const u = user.value;
    if (!u) {
        return false;
    }
    return (
        avatarBlob.value !== null ||
        form.name.trim() !== u.name ||
        (showEmailField.value && form.email.trim() !== (u.email ?? '')) ||
        form.favorite_competition_id !== idString(u.favorite_competition_id) ||
        form.favorite_club_id !== idString(u.favorite_club_id) ||
        form.favorite_national_team_id !== idString(u.favorite_national_team_id)
    );
});

const numberFormat = new Intl.NumberFormat(props.locale || 'es');

const stats = computed(() => {
    const s = data.value?.stats;
    if (!s) {
        return [];
    }
    return [
        { key: 'groups', icon: 'fa-users', label: t.stat_groups, value: numberFormat.format(s.groups_count) },
        { key: 'predictions', icon: 'fa-bullseye', label: t.stat_predictions, value: numberFormat.format(s.predictions_answered) },
        { key: 'accuracy', icon: 'fa-check', label: t.stat_accuracy, value: s.accuracy_pct === null ? '–' : `${s.accuracy_pct}%` },
        { key: 'points', icon: 'fa-star', label: t.stat_points, value: numberFormat.format(s.total_points) },
    ];
});

const googleBanner = computed(() => {
    switch (googleResult.value) {
        case 'linked':
            return { kind: 'ok', icon: 'fa-circle-check', text: t.google_linked };
        case 'already_linked':
            return { kind: 'info', icon: 'fa-circle-info', text: t.google_already_linked };
        case 'already_used':
            return { kind: 'error', icon: 'fa-circle-xmark', text: t.google_already_used };
        case 'expired':
            return { kind: 'warn', icon: 'fa-clock', text: t.google_expired };
        case 'failed':
            return { kind: 'error', icon: 'fa-circle-xmark', text: t.google_failed };
        default:
            return null;
    }
});

function idString(value: number | null | undefined): string {
    return value === null || value === undefined ? '' : String(value);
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
    const statusCode = error instanceof HttpError ? error.status : -1;
    if (statusCode === 401 || statusCode === 419) {
        return { kind: 'session', message: t.error_session_expired };
    }
    if (statusCode === 0) {
        return { kind: 'network', message: t.error_network };
    }
    return { kind: 'generic', message: t.error_generic };
}

function fillForm(u: ProfileUser) {
    form.name = u.name;
    form.email = u.email ?? '';
    form.favorite_competition_id = idString(u.favorite_competition_id);
    form.favorite_club_id = idString(u.favorite_club_id);
    form.favorite_national_team_id = idString(u.favorite_national_team_id);
}

async function load() {
    status.value = 'loading';
    props.onFallback?.(false);
    try {
        const body: ProfileData = await request(props.dataUrl);
        data.value = body;
        fillForm(body.user);
        status.value = 'ready';
        props.onReady?.();
        if (body.user.favorite_competition_id) {
            loadClubs(String(body.user.favorite_competition_id), idString(body.user.favorite_club_id));
        }
    } catch (error) {
        const described = describe(error);
        errorKind.value = described.kind;
        errorMessage.value = described.message;
        status.value = 'error';
        // Red o servidor caidos: el formulario Blade sigue funcionando; sesion caducada: solo el aviso
        props.onFallback?.(described.kind !== 'session');
    }
}

async function loadClubs(competitionId: string, keepClubId = '') {
    const requestId = ++clubsRequest;
    clubs.value = [];
    if (!competitionId || !data.value) {
        clubsState.value = 'idle';
        return;
    }
    clubsState.value = 'loading';
    try {
        const url = data.value.links.clubs_url_template.replace('{id}', encodeURIComponent(competitionId));
        const list = await request(url);
        if (requestId !== clubsRequest) {
            return;
        }
        clubs.value = Array.isArray(list) ? list.map((team: any) => ({ id: team.id, name: team.name })) : [];
        clubsState.value = 'ready';
        form.favorite_club_id = keepClubId && clubs.value.some((club) => String(club.id) === keepClubId) ? keepClubId : '';
    } catch {
        if (requestId === clubsRequest) {
            clubsState.value = 'error';
        }
    }
}

function onCompetitionChange() {
    form.favorite_club_id = '';
    loadClubs(form.favorite_competition_id);
}

// --- Foto: recorte cuadrado centrado a 512 px (los GIF se suben tal cual para no perder la animacion) ---
async function cropSquare(file: File): Promise<Blob> {
    if (file.type === 'image/gif') {
        return file;
    }
    const url = URL.createObjectURL(file);
    try {
        const img = await new Promise<HTMLImageElement>((resolve, reject) => {
            const image = new Image();
            image.onload = () => resolve(image);
            image.onerror = reject;
            image.src = url;
        });
        const side = Math.min(img.naturalWidth, img.naturalHeight);
        if (!side) {
            return file;
        }
        const size = Math.min(AVATAR_SIZE, side);
        const canvas = document.createElement('canvas');
        canvas.width = size;
        canvas.height = size;
        const context = canvas.getContext('2d');
        if (!context) {
            return file;
        }
        context.drawImage(img, (img.naturalWidth - side) / 2, (img.naturalHeight - side) / 2, side, side, 0, 0, size, size);
        const blob = await new Promise<Blob | null>((resolve) => canvas.toBlob(resolve, 'image/jpeg', 0.9));
        return blob ?? file;
    } catch {
        return file;
    } finally {
        URL.revokeObjectURL(url);
    }
}

async function onFileChange(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    input.value = '';
    if (!file) {
        return;
    }
    delete fieldErrors.value.avatar;
    if (!/^image\/(jpeg|png|gif|webp)$/.test(file.type)) {
        fieldErrors.value = { ...fieldErrors.value, avatar: t.photo_invalid };
        return;
    }
    if (file.size > MAX_AVATAR_BYTES) {
        fieldErrors.value = { ...fieldErrors.value, avatar: t.photo_too_big };
        return;
    }
    const blob = await cropSquare(file);
    setAvatar(blob);
    announcement.value = t.photo_pending;
}

function setAvatar(blob: Blob | null) {
    if (avatarPreview.value) {
        URL.revokeObjectURL(avatarPreview.value);
    }
    avatarBlob.value = blob;
    avatarPreview.value = blob ? URL.createObjectURL(blob) : null;
}

// --- Guardar ---
async function save() {
    if (!user.value || saving.value) {
        return;
    }
    fieldErrors.value = {};
    formError.value = '';
    if (!form.name.trim()) {
        fieldErrors.value = { name: t.name_required };
        await nextTick();
        document.getElementById('pf-name')?.focus();
        return;
    }

    const body = new FormData();
    body.append('_method', 'PUT');
    body.append('name', form.name.trim());
    if (showEmailField.value) {
        body.append('email', form.email.trim());
    }
    body.append('favorite_competition_id', form.favorite_competition_id);
    body.append('favorite_club_id', form.favorite_club_id);
    body.append('favorite_national_team_id', form.favorite_national_team_id);
    if (avatarBlob.value) {
        const ext = avatarBlob.value.type === 'image/gif' ? 'gif' : avatarBlob.value.type === 'image/png' ? 'png' : avatarBlob.value.type === 'image/webp' ? 'webp' : 'jpg';
        body.append('avatar', avatarBlob.value, `avatar.${ext}`);
    }

    saving.value = true;
    try {
        const response = await request(props.updateUrl, { method: 'POST', body });
        if (data.value && response?.user) {
            data.value.user = response.user;
            fillForm(response.user);
        }
        setAvatar(null);
        avatarBroken.value = false;
        announcement.value = t.saved;
        window.showSuccessToast?.(t.saved);
    } catch (error) {
        if (error instanceof HttpError && error.status === 422) {
            const errors: Record<string, string[]> = error.body?.errors ?? {};
            fieldErrors.value = Object.fromEntries(Object.entries(errors).map(([key, messages]) => [key, messages[0]]));
            formError.value = t.error_validation;
            await nextTick();
            document.querySelector<HTMLElement>('.pf [aria-invalid="true"]')?.focus();
        } else {
            const described = describe(error);
            formError.value = described.message;
            window.showErrorToast?.(described.message);
        }
    } finally {
        saving.value = false;
    }
}

// --- Copiar ID ---
async function copyId() {
    const value = user.value?.unique_id;
    if (!value) {
        return;
    }
    let ok = false;
    try {
        await navigator.clipboard.writeText(value);
        ok = true;
    } catch {
        const area = document.createElement('textarea');
        area.value = value;
        area.setAttribute('readonly', '');
        area.style.position = 'fixed';
        area.style.opacity = '0';
        document.body.appendChild(area);
        area.select();
        try {
            ok = document.execCommand('copy');
        } catch {
            ok = false;
        }
        area.remove();
    }
    announcement.value = ok ? t.copied : t.copy_failed;
    if (ok) {
        copied.value = true;
        window.clearTimeout(copiedTimer);
        copiedTimer = window.setTimeout(() => (copied.value = false), 2000);
    } else {
        window.showErrorToast?.(t.copy_failed);
    }
}

// --- Borrar cuenta ---
function openDelete(event: MouseEvent) {
    // Safari/iOS no enfoca el boton al pulsarlo: asi el sheet devuelve el foco aqui al cerrarse
    (event.currentTarget as HTMLElement | null)?.focus();
    deleteStep.value = 1;
    deleteText.value = '';
    deleteError.value = '';
    deleteOpen.value = true;
}

async function confirmDelete() {
    if (deleteStep.value === 1) {
        if (deleteText.value.trim() === 'DELETE') {
            deleteStep.value = 2;
        }
        return;
    }
    deleting.value = true;
    deleteError.value = '';
    try {
        const response = await request(props.deleteUrl, {
            method: 'DELETE',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({ confirm_delete: 'DELETE' }),
        });
        window.location.href = response?.redirect || '/';
    } catch (error) {
        deleteError.value = error instanceof HttpError && error.status === 422 ? t.delete_error : describe(error).message;
        deleting.value = false;
    }
}

function reloadPage() {
    window.location.reload();
}

function readGoogleResult() {
    const params = new URLSearchParams(window.location.search);
    const value = params.get('google');
    if (value && ['linked', 'already_used', 'already_linked', 'expired', 'failed'].includes(value)) {
        googleResult.value = value as GoogleResult;
        // Se quita de la URL para que no reaparezca al recargar
        params.delete('google');
        const query = params.toString();
        window.history.replaceState(window.history.state, '', window.location.pathname + (query ? `?${query}` : '') + window.location.hash);
    }
}

watch(googleResult, (value) => {
    if (value && googleBanner.value) {
        announcement.value = googleBanner.value.text;
    }
});

onMounted(() => {
    readGoogleResult();
    load();
});

onBeforeUnmount(() => {
    window.clearTimeout(copiedTimer);
    setAvatar(null);
});

declare global {
    interface Window {
        showSuccessToast?: (message: string, duration?: number) => void;
        showErrorToast?: (message: string, duration?: number) => void;
    }
}
</script>

<template>
    <section class="pf" :class="{ 'pf--dark': isDark }" :aria-busy="status === 'loading' ? 'true' : 'false'" :aria-label="t.title">
        <p class="gr__sr" aria-live="polite">{{ announcement }}</p>

        <!-- Cargando -->
        <div v-if="status === 'loading'" class="pf__skeleton" aria-hidden="true">
            <span class="pf__sk pf__sk--hero"></span>
            <span class="pf__sk pf__sk--block"></span>
            <span class="pf__sk pf__sk--block"></span>
        </div>

        <!-- Error -->
        <div v-else-if="status === 'error'" class="pf__notice" role="alert">
            <i class="fas" :class="errorKind === 'session' ? 'fa-user-clock' : 'fa-triangle-exclamation'" aria-hidden="true"></i>
            <span>{{ errorMessage }}</span>
            <template v-if="errorKind === 'session'">
                <button type="button" class="pf__chip-btn" @click="reloadPage">{{ t.reload }}</button>
                <a class="pf__chip-btn" :href="loginUrl">{{ t.login }}</a>
            </template>
            <button v-else type="button" class="pf__chip-btn" @click="load">{{ t.retry }}</button>
        </div>

        <template v-else-if="data && user">
            <!-- Resultado de vincular Google -->
            <div v-if="googleBanner" class="pf__banner" :class="`pf__banner--${googleBanner.kind}`" role="status">
                <i class="fas" :class="googleBanner.icon" aria-hidden="true"></i>
                <span>{{ googleBanner.text }}</span>
                <button type="button" class="pf__banner-close" :aria-label="t.dismiss" @click="googleResult = null">
                    <i class="fas fa-xmark" aria-hidden="true"></i>
                </button>
            </div>

            <!-- Cabecera -->
            <header class="pf__hero">
                <div class="pf__avatar-wrap">
                    <span class="pf__avatar">
                        <img v-if="avatarSrc" :src="avatarSrc" alt="" @error="avatarBroken = true">
                        <span v-else aria-hidden="true">{{ initials(user.name) }}</span>
                    </span>
                    <button
                        type="button"
                        class="pf__avatar-btn"
                        :aria-label="t.change_photo"
                        :title="t.change_photo"
                        aria-describedby="pf-avatar-help"
                        @click="fileInput?.click()"
                    >
                        <i class="fas fa-camera" aria-hidden="true"></i>
                    </button>
                    <input
                        ref="fileInput"
                        class="gr__sr"
                        type="file"
                        accept="image/jpeg,image/png,image/gif,image/webp"
                        tabindex="-1"
                        aria-hidden="true"
                        @change="onFileChange"
                    >
                </div>
                <div class="pf__hero-text">
                    <h1 class="pf__name">{{ user.name }}</h1>
                    <div class="pf__id">
                        <span>{{ t.your_id }}: <strong>{{ user.unique_id }}</strong></span>
                        <button type="button" class="pf__icon-btn" :aria-label="t.copy_id" :title="t.copy_id" @click="copyId">
                            <i class="fas" :class="copied ? 'fa-check' : 'fa-copy'" aria-hidden="true"></i>
                        </button>
                    </div>
                    <p id="pf-avatar-help" class="pf__avatar-help" :class="{ 'is-error': fieldErrors.avatar }">
                        <template v-if="fieldErrors.avatar">{{ fieldErrors.avatar }}</template>
                        <template v-else-if="avatarBlob">
                            {{ t.photo_pending }}
                            <button type="button" class="pf__link" @click="setAvatar(null)">{{ t.remove_new_photo }}</button>
                        </template>
                    </p>
                </div>
            </header>

            <!-- Stats -->
            <ul class="pf__stats" :aria-label="t.stats_title">
                <li v-for="item in stats" :key="item.key" class="pf__stat">
                    <i class="fas" :class="item.icon" aria-hidden="true"></i>
                    <strong>{{ item.value }}</strong>
                    <span>{{ item.label }}</span>
                </li>
            </ul>

            <!-- Tu cuenta -->
            <section class="pf__card" aria-labelledby="pf-account-title">
                <h2 id="pf-account-title" class="pf__card-title"><i class="fas fa-shield-halved" aria-hidden="true"></i> {{ t.account_title }}</h2>
                <template v-if="isNameAccount">
                    <p class="pf__text">
                        <i class="fas fa-mobile-screen pf__text-icon" aria-hidden="true"></i>
                        <span>{{ isIOS || isNative ? t.account_name_ios : t.account_name_text }}</span>
                    </p>
                    <a v-if="canLinkHere" class="pf__btn pf__btn--google" :href="data.links.google_link_url!">
                        <svg width="16" height="16" viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z" fill="#4285F4" />
                            <path d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z" fill="#34A853" />
                            <path d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z" fill="#FBBC05" />
                            <path d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z" fill="#EA4335" />
                        </svg>
                        {{ t.link_google }}
                    </a>
                    <p v-else-if="!isIOS && account?.can_link_google" class="pf__hint">
                        <i class="fas fa-laptop" aria-hidden="true"></i>
                        <span>{{ t.link_google_web.replace(':host', webHost) }}</span>
                    </p>
                </template>
                <template v-else>
                    <p class="pf__text">
                        <svg class="pf__text-icon" width="16" height="16" viewBox="0 0 24 24" aria-hidden="true">
                            <path d="M22.56 12.25c0-.78-.07-1.53-.2-2.25H12v4.26h5.92c-.26 1.37-1.04 2.53-2.21 3.31v2.77h3.57c2.08-1.92 3.28-4.74 3.28-8.09z" fill="#4285F4" />
                            <path d="M12 23c2.97 0 5.46-.98 7.28-2.66l-3.57-2.77c-.98.66-2.23 1.06-3.71 1.06-2.86 0-5.29-1.93-6.16-4.53H2.18v2.84C3.99 20.53 7.7 23 12 23z" fill="#34A853" />
                            <path d="M5.84 14.09c-.22-.66-.35-1.36-.35-2.09s.13-1.43.35-2.09V7.07H2.18C1.43 8.55 1 10.22 1 12s.43 3.45 1.18 4.93l2.85-2.22.81-.62z" fill="#FBBC05" />
                            <path d="M12 5.38c1.62 0 3.06.56 4.21 1.64l3.15-3.15C17.45 2.09 14.97 1 12 1 7.7 1 3.99 3.47 2.18 7.07l3.66 2.84c.87-2.6 3.3-4.53 6.16-4.53z" fill="#EA4335" />
                        </svg>
                        <span>
                            {{ t.account_google_text }}
                            <strong v-if="account?.google_email" class="pf__email">{{ account.google_email }}</strong>
                        </span>
                    </p>
                </template>
            </section>

            <!-- Datos y favoritos -->
            <form class="pf__card pf__form" novalidate @submit.prevent="save">
                <h2 class="pf__card-title"><i class="fas fa-user" aria-hidden="true"></i> {{ t.data_title }}</h2>

                <div class="pf__field">
                    <label class="pf__label" for="pf-name">{{ t.name_label }}</label>
                    <input
                        id="pf-name"
                        v-model="form.name"
                        class="pf__input"
                        type="text"
                        maxlength="255"
                        required
                        autocomplete="nickname"
                        :aria-invalid="fieldErrors.name ? 'true' : 'false'"
                        :aria-describedby="fieldErrors.name ? 'pf-name-error' : undefined"
                    >
                    <p v-if="fieldErrors.name" id="pf-name-error" class="pf__error">{{ fieldErrors.name }}</p>
                </div>

                <div v-if="showEmailField" class="pf__field">
                    <label class="pf__label" for="pf-email">{{ t.email_label }}</label>
                    <input
                        id="pf-email"
                        v-model="form.email"
                        class="pf__input"
                        type="email"
                        maxlength="255"
                        autocomplete="email"
                        :aria-invalid="fieldErrors.email ? 'true' : 'false'"
                        :aria-describedby="fieldErrors.email ? 'pf-email-error' : undefined"
                    >
                    <p v-if="fieldErrors.email" id="pf-email-error" class="pf__error">{{ fieldErrors.email }}</p>
                </div>

                <h2 class="pf__card-title pf__card-title--sub"><i class="fas fa-heart" aria-hidden="true"></i> {{ t.favorites_title }}</h2>

                <div class="pf__field">
                    <label class="pf__label" for="pf-competition">{{ t.favorite_competition }}</label>
                    <select
                        id="pf-competition"
                        v-model="form.favorite_competition_id"
                        class="pf__input"
                        :aria-invalid="fieldErrors.favorite_competition_id ? 'true' : 'false'"
                        @change="onCompetitionChange"
                    >
                        <option value="">{{ t.select_competition }}</option>
                        <option v-for="option in data.options.competitions" :key="option.id" :value="String(option.id)">{{ option.name }}</option>
                    </select>
                    <p v-if="fieldErrors.favorite_competition_id" class="pf__error">{{ fieldErrors.favorite_competition_id }}</p>
                </div>

                <div class="pf__field">
                    <label class="pf__label" for="pf-club">{{ t.favorite_club }}</label>
                    <select
                        id="pf-club"
                        v-model="form.favorite_club_id"
                        class="pf__input"
                        :disabled="!form.favorite_competition_id || clubsState === 'loading'"
                        :aria-invalid="fieldErrors.favorite_club_id ? 'true' : 'false'"
                        aria-describedby="pf-club-help"
                    >
                        <option value="">
                            {{ !form.favorite_competition_id ? t.select_competition_first : clubsState === 'loading' ? t.clubs_loading : t.select_club }}
                        </option>
                        <option v-for="club in clubs" :key="club.id" :value="String(club.id)">{{ club.name }}</option>
                    </select>
                    <p id="pf-club-help" class="pf__help" :class="{ 'is-error': clubsState === 'error' || fieldErrors.favorite_club_id }">
                        <template v-if="fieldErrors.favorite_club_id">{{ fieldErrors.favorite_club_id }}</template>
                        <template v-else-if="clubsState === 'error'">
                            {{ t.clubs_error }}
                            <button type="button" class="pf__link" @click="loadClubs(form.favorite_competition_id, form.favorite_club_id)">{{ t.retry }}</button>
                        </template>
                    </p>
                </div>

                <div class="pf__field">
                    <label class="pf__label" for="pf-national">{{ t.favorite_national_team }}</label>
                    <select
                        id="pf-national"
                        v-model="form.favorite_national_team_id"
                        class="pf__input"
                        :aria-invalid="fieldErrors.favorite_national_team_id ? 'true' : 'false'"
                    >
                        <option value="">{{ t.select_national_team }}</option>
                        <option v-for="option in data.options.national_teams" :key="option.id" :value="String(option.id)">{{ option.name }}</option>
                    </select>
                    <p v-if="fieldErrors.favorite_national_team_id" class="pf__error">{{ fieldErrors.favorite_national_team_id }}</p>
                </div>

                <p v-if="formError" class="pf__error pf__error--form" role="alert">{{ formError }}</p>

                <button type="submit" class="pf__btn pf__btn--primary" :disabled="saving || !dirty">
                    <i class="fas" :class="saving ? 'fa-spinner fa-spin' : 'fa-floppy-disk'" aria-hidden="true"></i>
                    {{ saving ? t.saving : dirty ? t.save : t.no_changes }}
                </button>
            </form>

            <!-- Zona de peligro -->
            <section class="pf__card pf__danger" aria-labelledby="pf-danger-title">
                <h2 id="pf-danger-title" class="pf__card-title"><i class="fas fa-triangle-exclamation" aria-hidden="true"></i> {{ t.danger_title }}</h2>
                <p class="pf__text pf__text--muted">{{ t.delete_warning }}</p>
                <button type="button" class="pf__btn pf__btn--danger-outline" @click="openDelete">
                    <i class="fas fa-trash-can" aria-hidden="true"></i> {{ t.delete_button }}
                </button>
            </section>
        </template>

        <PmSheet
            :open="deleteOpen"
            :title="deleteStep === 1 ? t.delete_sheet_title : t.delete_step2_title"
            :close-label="t.close"
            :is-dark="isDark"
            :busy="deleting"
            @close="deleteOpen = false"
        >
            <form id="pf-delete-form" class="pmd-form" novalidate @submit.prevent="confirmDelete">
                <template v-if="deleteStep === 1">
                    <p class="pmd-form__hint">{{ t.delete_warning }}</p>
                    <label class="pmd-form__label" for="pf-delete-input">{{ t.delete_confirm_label }}</label>
                    <input
                        id="pf-delete-input"
                        v-model="deleteText"
                        data-autofocus
                        class="pmd-form__input"
                        type="text"
                        autocomplete="off"
                        autocapitalize="characters"
                        spellcheck="false"
                        :placeholder="t.delete_placeholder"
                    >
                </template>
                <p v-else class="pmd-form__warning" role="status">{{ t.delete_step2_warning }}</p>
                <p class="pmd-form__error" role="alert">{{ deleteError }}</p>
            </form>
            <template #footer>
                <button
                    type="submit"
                    form="pf-delete-form"
                    class="pmh__btn pmd-btn--danger"
                    :disabled="deleting || (deleteStep === 1 && deleteText.trim() !== 'DELETE')"
                >
                    {{ deleting ? t.deleting : deleteStep === 1 ? t.delete_continue : t.delete_confirm_button }}
                </button>
                <button type="button" class="pmh__btn pmh__btn--ghost" :disabled="deleting" @click="deleteOpen = false">{{ t.cancel }}</button>
            </template>
        </PmSheet>
    </section>
</template>
