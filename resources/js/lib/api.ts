import { QueryClient, useMutation, useQuery, useQueryClient, type UseQueryResult } from '@tanstack/react-query';
import { toast } from './feedback';

export class ApiError extends Error {
    constructor(
        public status: number,
        message: string,
        public errors: Record<string, string> = {},
    ) {
        super(message);
    }
}

type Method = 'GET' | 'POST' | 'PUT' | 'PATCH' | 'DELETE';

const root = document.getElementById('root')!;
export const isAdmin = root.dataset.side === 'admin';
export const appName = root.dataset.name || 'CommercePilot AI';

/** The workspace is sent with every request, so two browser tabs can show two workspaces. */
let workspace: number | null = Number(localStorage.getItem('workspace')) || null;
export const currentWorkspace = () => workspace;
export function chooseWorkspace(id: number) {
    workspace = id;
    localStorage.setItem('workspace', String(id));
}

const cookie = (name: string) => decodeURIComponent(document.cookie.split('; ').find((c) => c.startsWith(`${name}=`))?.slice(name.length + 1) ?? '');

export async function api<T = unknown>(method: Method, path: string, body?: unknown): Promise<T> {
    const form = body instanceof FormData || body instanceof Blob;
    const send = () =>
        fetch(`/api${isAdmin ? '/admin' : ''}${path}`, {
            method,
            headers: {
                Accept: 'application/json',
                'X-XSRF-TOKEN': cookie('XSRF-TOKEN'),
                ...(workspace && !isAdmin ? { 'X-Tenant-Id': String(workspace) } : {}),
                ...(body && !form ? { 'Content-Type': 'application/json' } : {}),
                ...(body instanceof Blob ? { 'Content-Type': 'application/octet-stream' } : {}),
            },
            body: form ? (body as BodyInit) : body ? JSON.stringify(body) : undefined,
        });
    let response: Response;
    try {
        response = await send();
        if (response.status === 419) response = await send(); // The answer carried a fresh token.
    } catch {
        throw new ApiError(0, 'No connection. Check your internet and try again.');
    }
    const data = response.headers.get('content-type')?.includes('json') ? await response.json() : null;
    if (response.ok) return data as T;
    const errors = Object.fromEntries(Object.entries((data?.errors ?? {}) as Record<string, string[]>).map(([k, v]) => [k, String(v[0] ?? v)]));
    const text = response.status >= 500 || !data?.message ? 'Something went wrong on our side. Try again in a moment.' : response.status === 429 ? 'That was a bit fast. Wait a minute and try again.' : data.message;
    throw new ApiError(response.status, text, errors);
}

export const queries = new QueryClient({
    defaultOptions: { queries: { staleTime: 15_000, retry: (n, e) => n < 1 && !(e instanceof ApiError && e.status > 0 && e.status < 500) } },
});

export type Loaded<T> = UseQueryResult<T, Error>;

/** Reads an address. `every` repeats it, for pages that show work in progress. */
export function useGet<T>(path: string | null, every?: (data: T | undefined) => number | false): Loaded<T> {
    return useQuery<T, Error>({ queryKey: [path], queryFn: () => api<T>('GET', path!), enabled: path !== null, refetchInterval: every ? (q) => every(q.state.data as T | undefined) : false, placeholderData: (old) => old as never });
}

type Send<R> = { method?: Method; path: string; body?: unknown; say?: string; then?: (result: R) => void };

/** Sends a change, then refreshes what is on screen. Problems with a field stay next to it, the rest is shown as a message. */
export function useSend<R = any>() {
    const client = useQueryClient();
    const m = useMutation<R, ApiError, Send<R>>({
        mutationFn: ({ method = 'POST', path, body }) => api<R>(method, path, body),
        onSuccess: (result, { say, then }) => {
            const fresh = client.invalidateQueries();
            if (say) toast(say);
            then?.(result);
            // Buttons stay locked until the lists are up to date and a moment longer: a click already on its way must not hit a row that moved there.
            return fresh.then(() => new Promise<void>((done) => setTimeout(done, 250)));
        },
        onError: (e) => {
            if (!Object.keys(e.errors).length) toast(e.message, 'bad');
        },
    });
    return { send: m.mutate, busy: m.isPending, now: m.isPending ? m.variables?.path : null, errors: m.error?.errors ?? {}, problem: m.error?.message ?? null, clear: m.reset };
}

export const download = (path: string) => `/api${isAdmin ? '/admin' : ''}${path}${isAdmin ? '' : `${path.includes('?') ? '&' : '?'}workspace=${workspace}`}`;

/** "?a=1&b=2" from the values that are set. */
export function search(values: Record<string, string | number | undefined | null>): string {
    const s = new URLSearchParams(Object.entries(values).flatMap(([k, v]) => (v ? [[k, String(v)]] : []))).toString();
    return s ? `?${s}` : '';
}
