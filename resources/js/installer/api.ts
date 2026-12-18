let csrf = '';

export function setCsrf(token: string): void {
    csrf = token;
}

export class ApiError extends Error {
    constructor(
        message: string,
        public status: number,
        public errors: Record<string, string[]> = {},
    ) {
        super(message);
    }
}

export async function call<T>(method: 'GET' | 'POST', path: string, body?: unknown): Promise<T> {
    const isForm = body instanceof FormData;
    const send = () =>
        fetch(`/install/api/${path}`, {
            method,
            credentials: 'same-origin',
            headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf, ...(body && !isForm ? { 'Content-Type': 'application/json' } : {}) },
            body: body === undefined ? undefined : isForm ? body : JSON.stringify(body),
            signal: AbortSignal.timeout(path.startsWith('tasks/') ? 60_000 : 30_000), // a restarting dev server can leave a request hanging: give up and ask again
        });
    let res: Response;
    try {
        try {
            res = await send();
        } catch {
            // `php artisan serve` restarts itself whenever .env changes and drops the request in flight; every step is idempotent, so try once more.
            await new Promise((r) => setTimeout(r, 2500));
            res = await send();
        }
    } catch {
        throw new ApiError('The server could not be reached. Check your connection and try again.', 0);
    }
    if (res.status === 419) {
        throw new ApiError('The page was open too long. Reload it to continue (your progress is saved).', 419);
    }
    const text = await res.text();
    let data: unknown = null;
    try {
        data = text ? JSON.parse(text) : null;
    } catch {
        /* not JSON */
    }
    if (!res.ok) {
        const d = (data ?? {}) as { message?: string; errors?: Record<string, string[]> };
        throw new ApiError(res.status === 404 ? 'The installer is closed: this server is already installed.' : (d.message ?? `Unexpected server response (${res.status}).`), res.status, d.errors ?? {});
    }
    return data as T;
}

export const post = <T,>(path: string, body?: unknown) => call<T>('POST', path, body ?? {});
