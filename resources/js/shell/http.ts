/**
 * T101: shell comun de red para las islas Vue (Blade sigue siendo el router, no es una SPA).
 *
 * - CSRF (meta csrf-token), Accept: application/json, X-Requested-With y credentials same-origin.
 * - Timeout (AbortController) y errores tipados (HttpError: status 0 = sin red/timeout).
 * - 401: lleva a /login (una sola vez).
 * - 419: renueva el token CSRF pidiendo la pagina actual y reintenta UNA vez; si no se puede,
 *   recarga la pagina una sola vez (guardia en sessionStorage, sin bucles).
 * - Sin red o 5xx: toast comun es/en (con antirrebote). `silent: true` para polling: sin toast.
 */

export class HttpError extends Error {
    constructor(
        public status: number,
        public code?: string,
        public serverMessage?: string,
        public body: any = null
    ) {
        super(`HTTP ${status}`);
    }

    get isNetwork(): boolean {
        return this.status === 0;
    }
}

export interface HttpOptions {
    method?: string;
    /** Objeto (se envia como JSON), FormData o string ya serializado. */
    body?: unknown;
    headers?: Record<string, string>;
    timeoutMs?: number;
    /** Polling/segundo plano: no muestra toast ante fallos de red o 5xx. */
    silent?: boolean;
    /** Por defecto true: ante 401 se navega a /login. */
    redirectOn401?: boolean;
    signal?: AbortSignal;
    /** Antirrebote y cache del navegador: por defecto 'default'. */
    cache?: RequestCache;
}

const DEFAULT_TIMEOUT = 20000;
const RELOAD_GUARD_KEY = 'offside:csrf-reload';
const TOAST_THROTTLE_MS = 8000;

const MESSAGES = {
    es: {
        network: 'Sin conexión. Revisa tu red e inténtalo de nuevo.',
        server: 'El servidor no responde ahora mismo. Inténtalo de nuevo en unos segundos.',
    },
    en: {
        network: 'No connection. Check your network and try again.',
        server: 'The server is not responding right now. Please try again in a few seconds.',
    },
} as const;

let lastToastAt = 0;
let redirecting = false;

export function csrfToken(): string {
    return document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]')?.content ?? '';
}

function locale(): 'es' | 'en' {
    return (document.documentElement.lang || '').toLowerCase().startsWith('en') ? 'en' : 'es';
}

function notify(kind: 'network' | 'server') {
    const now = Date.now();
    if (now - lastToastAt < TOAST_THROTTLE_MS) {
        return;
    }
    lastToastAt = now;
    import('../toast-helper.js')
        .then((m) => m.showErrorToast(MESSAGES[locale()][kind]))
        .catch(() => {});
}

function goToLogin() {
    if (redirecting) {
        return;
    }
    redirecting = true;
    window.location.assign('/login');
}

/** Pide la pagina actual y copia su csrf-token al <meta>. Devuelve true si cambio. */
async function refreshCsrf(): Promise<boolean> {
    try {
        const response = await fetch(window.location.href, {
            headers: { Accept: 'text/html', 'X-Requested-With': 'XMLHttpRequest' },
            credentials: 'same-origin',
            cache: 'no-store',
        });
        if (!response.ok) {
            return false;
        }
        const html = await response.text();
        const match = html.match(/<meta[^>]+name=["']csrf-token["'][^>]+content=["']([^"']+)["']/i);
        const fresh = match?.[1];
        const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
        if (!fresh || !meta || fresh === meta.content) {
            return false;
        }
        meta.content = fresh;
        return true;
    } catch {
        return false;
    }
}

function reloadOnce(): boolean {
    try {
        const last = Number(sessionStorage.getItem(RELOAD_GUARD_KEY) || 0);
        if (Date.now() - last < 60000) {
            return false;
        }
        sessionStorage.setItem(RELOAD_GUARD_KEY, String(Date.now()));
    } catch {
        return false;
    }
    window.location.reload();
    return true;
}

async function send(url: string, options: HttpOptions): Promise<Response> {
    const method = (options.method ?? 'GET').toUpperCase();
    // FormData y strings (JSON ya serializado por quien llama) se envian tal cual
    const isForm = (typeof FormData !== 'undefined' && options.body instanceof FormData) || typeof options.body === 'string';
    const controller = new AbortController();
    let timedOut = false;
    const timer = window.setTimeout(() => {
        timedOut = true;
        controller.abort();
    }, options.timeoutMs ?? DEFAULT_TIMEOUT);
    const onAbort = () => controller.abort();
    options.signal?.addEventListener('abort', onAbort);

    const headers: Record<string, string> = {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
        ...(method !== 'GET' ? { 'X-CSRF-TOKEN': csrfToken() } : {}),
        ...(options.body !== undefined && !isForm ? { 'Content-Type': 'application/json' } : {}),
        ...options.headers,
    };

    try {
        return await fetch(url, {
            method,
            headers,
            credentials: 'same-origin',
            cache: options.cache,
            body: options.body === undefined ? undefined : isForm ? (options.body as FormData | string) : JSON.stringify(options.body),
            signal: controller.signal,
        });
    } catch (error) {
        if (options.signal?.aborted && !timedOut) {
            throw error; // cancelada por quien llama: que lo trate como AbortError
        }
        throw new HttpError(0, timedOut ? 'timeout' : 'network');
    } finally {
        window.clearTimeout(timer);
        options.signal?.removeEventListener('abort', onAbort);
    }
}

async function parse(response: Response): Promise<any> {
    if (response.status === 204) {
        return null;
    }
    try {
        return await response.json();
    } catch {
        return null;
    }
}

export async function http<T = any>(url: string, options: HttpOptions = {}): Promise<T> {
    let response: Response;
    try {
        response = await send(url, options);
        if (response.status === 419) {
            if (await refreshCsrf()) {
                response = await send(url, options);
            } else if (reloadOnce()) {
                throw new HttpError(419, 'csrf_reload');
            }
        }
    } catch (error) {
        if (error instanceof HttpError && error.status === 0 && !options.silent) {
            notify('network');
        }
        throw error;
    }

    const data = await parse(response);
    if (response.ok) {
        return data as T;
    }

    const error = new HttpError(response.status, data?.error ?? data?.code, data?.message, data);
    if (response.status === 401 && options.redirectOn401 !== false) {
        goToLogin();
    } else if (response.status >= 500 && !options.silent) {
        notify('server');
    }
    throw error;
}

export interface HttpResult<T = any> {
    ok: boolean;
    status: number;
    data: T | null;
}

/** Variante que no lanza: devuelve { ok, status, data } (status 0 = sin red). Para islas con logica por codigo. */
export async function httpResult<T = any>(url: string, options: HttpOptions = {}): Promise<HttpResult<T>> {
    try {
        return { ok: true, status: 200, data: await http<T>(url, options) };
    } catch (error) {
        if (error instanceof HttpError) {
            return { ok: false, status: error.status, data: error.body };
        }
        return { ok: false, status: 0, data: null };
    }
}
