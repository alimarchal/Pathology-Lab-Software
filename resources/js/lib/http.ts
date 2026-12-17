import { markSessionExpired } from '@/lib/session';

export type Errors = Record<string, string[]>;

/** Failure of a JSON request. `reason` is the stable backend business code (e.g. `duplicate_patient`). */
export class HttpError extends Error {
    readonly status: number;
    readonly reason: string | null;
    readonly errors: Errors;
    readonly context: Record<string, unknown> | null;

    constructor(status: number, message: string, reason: string | null = null, errors: Errors = {}, context: Record<string, unknown> | null = null) {
        super(message);
        this.name = 'HttpError';
        this.status = status;
        this.reason = reason;
        this.errors = errors;
        this.context = context;
    }

    /** First message per field, ready for <Field error>. */
    get firstErrors(): Record<string, string> {
        const out: Record<string, string> = {};
        for (const [k, v] of Object.entries(this.errors)) if (v[0] !== undefined) out[k] = v[0];
        return out;
    }
}

type Method = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';
type Query = Record<string, string | number | boolean | null | undefined | ReadonlyArray<string | number>>;

export interface RequestOptions {
    body?: unknown;
    query?: Query;
    signal?: AbortSignal;
    headers?: Record<string, string>;
}

function xsrf(): string | null {
    const m = /(?:^|;\s*)XSRF-TOKEN=([^;]+)/.exec(document.cookie);
    return m?.[1] ? decodeURIComponent(m[1]) : null;
}

export function buildUrl(url: string, query?: Query): string {
    if (!query) return url;
    const sp = new URLSearchParams();
    for (const [k, v] of Object.entries(query)) {
        if (v === null || v === undefined || v === '') continue;
        sp.append(k, Array.isArray(v) ? v.join(',') : String(v));
    }
    const qs = sp.toString();
    return qs ? `${url}${url.includes('?') ? '&' : '?'}${qs}` : url;
}

async function send(method: Method, url: string, opts: RequestOptions, accept: string): Promise<Response> {
    const headers: Record<string, string> = { Accept: accept, 'X-Requested-With': 'XMLHttpRequest', ...opts.headers };
    const token = xsrf();
    if (token) headers['X-XSRF-TOKEN'] = token;
    let body: BodyInit | undefined;
    if (opts.body instanceof FormData) body = opts.body;
    else if (opts.body !== undefined) {
        headers['Content-Type'] = 'application/json';
        body = JSON.stringify(opts.body);
    }
    const res = await fetch(buildUrl(url, opts.query), { method, headers, body, credentials: 'same-origin', signal: opts.signal });
    if (res.status === 419 || res.status === 401) markSessionExpired();
    return res;
}

async function toError(res: Response): Promise<HttpError> {
    let payload: { message?: string; reason?: string; errors?: Errors; context?: Record<string, unknown> } = {};
    try {
        payload = (await res.json()) as typeof payload;
    } catch {
        /* non-JSON error body */
    }
    const fallback = res.status === 419 ? 'Your session has expired.' : res.status === 403 ? 'You are not allowed to do this.' : res.statusText || 'Request failed';
    return new HttpError(res.status, payload.message ?? fallback, payload.reason ?? null, payload.errors ?? {}, payload.context ?? null);
}

/** JSON request. Resolves with the parsed body; rejects with HttpError (422 carries `errors`, business rules carry `reason`). */
export async function http<T>(method: Method, url: string, opts: RequestOptions = {}): Promise<T> {
    const res = await send(method, url, opts, 'application/json');
    if (!res.ok) throw await toError(res);
    if (res.status === 204) return undefined as T;
    return (await res.json()) as T;
}

/** Binary request (PDF): the Blob plus the suggested filename. */
export async function httpBlob(method: Method, url: string, opts: RequestOptions = {}): Promise<{ blob: Blob; filename: string | null }> {
    const res = await send(method, url, opts, 'application/pdf,application/octet-stream,*/*');
    if (!res.ok) throw await toError(res);
    const cd = res.headers.get('content-disposition') ?? '';
    const m = /filename\*?=(?:UTF-8'')?"?([^";]+)"?/i.exec(cd);
    return { blob: await res.blob(), filename: m?.[1] ? decodeURIComponent(m[1]) : null };
}

export const api = {
    get: <T>(url: string, query?: Query, signal?: AbortSignal) => http<T>('GET', url, { query, signal }),
    post: <T>(url: string, body?: unknown, signal?: AbortSignal) => http<T>('POST', url, { body: body ?? {}, signal }),
    put: <T>(url: string, body?: unknown) => http<T>('PUT', url, { body: body ?? {} }),
    patch: <T>(url: string, body?: unknown) => http<T>('PATCH', url, { body: body ?? {} }),
    delete: <T>(url: string, body?: unknown) => http<T>('DELETE', url, { body }),
};

/** Normalise Inertia `errors` (string) or Laravel 422 `errors` (string[]) to one message per field. */
export function firstErrors(errors: Record<string, string | string[] | undefined> | undefined): Record<string, string> {
    const out: Record<string, string> = {};
    if (!errors) return out;
    for (const [k, v] of Object.entries(errors)) {
        const msg = Array.isArray(v) ? v[0] : v;
        if (msg) out[k] = msg;
    }
    return out;
}
