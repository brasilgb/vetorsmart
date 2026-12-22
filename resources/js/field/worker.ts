import { SYNC_TAG, synchronize } from './sync';

/**
 * Service worker of the field app. It keeps the shell (/campo) and its built files so the app opens without a
 * connection, and delivers the queue in the background where the browser allows it. It never stores company data:
 * that lives in the browser database (store.ts). The server states which files to keep (FieldAppController::worker).
 */
type ExtendableEvent = Event & { waitUntil(promise: Promise<unknown>): void };
type FetchEvent = ExtendableEvent & {
    request: Request;
    respondWith(response: Promise<Response>): void;
};
type SyncEvent = ExtendableEvent & { tag: string };
type WorkerScope = {
    FIELD_ASSETS: { version: string; files: string[] };
    skipWaiting(): Promise<void>;
    clients: { claim(): Promise<void> };
    addEventListener(
        type: 'install' | 'activate',
        listener: (event: ExtendableEvent) => void,
    ): void;
    addEventListener(
        type: 'fetch',
        listener: (event: FetchEvent) => void,
    ): void;
    addEventListener(type: 'sync', listener: (event: SyncEvent) => void): void;
};

const scope = self as unknown as WorkerScope;
const PREFIX = 'campo-';
const SHELL = '/campo';
const SHELL_TIMEOUT_MS = 4_000;

const cacheName = () => PREFIX + scope.FIELD_ASSETS.version;

/** The page of the app itself, never the sign-in page a redirect would bring. */
const isShell = (response: Response) => response.ok && !response.redirected;

async function install(): Promise<void> {
    const cache = await caches.open(cacheName());
    const shell = await fetch(SHELL, { credentials: 'same-origin' });

    if (!isShell(shell)) {
        throw new Error('Sessão encerrada: o aplicativo não foi guardado.');
    }

    await cache.addAll(scope.FIELD_ASSETS.files);
    await cache.put(SHELL, shell);
    await scope.skipWaiting();
}

async function activate(): Promise<void> {
    const names = await caches.keys();

    await Promise.all(
        names
            .filter((name) => name.startsWith(PREFIX) && name !== cacheName())
            .map((name) => caches.delete(name)),
    );
    await scope.clients.claim();
}

/**
 * The network first, so a new version and an ended session show at once; the kept page when there is no answer in a
 * few seconds, which is the common case on a weak signal.
 */
async function openShell(request: Request): Promise<Response> {
    const kept = await caches.match(SHELL);

    try {
        const response = await fetch(
            request,
            kept ? { signal: AbortSignal.timeout(SHELL_TIMEOUT_MS) } : {},
        );

        return response.status >= 500 && kept ? kept : response;
    } catch (error) {
        if (kept) {
            return kept;
        }

        throw error;
    }
}

async function openFile(request: Request): Promise<Response> {
    return (await caches.match(request)) ?? fetch(request);
}

scope.addEventListener('install', (event) => event.waitUntil(install()));
scope.addEventListener('activate', (event) => event.waitUntil(activate()));

scope.addEventListener('fetch', (event) => {
    const url = new URL(event.request.url);

    if (event.request.method !== 'GET' || url.origin !== location.origin) {
        return;
    }

    if (event.request.mode === 'navigate' && url.pathname === SHELL) {
        event.respondWith(openShell(event.request));
    } else if (url.pathname.startsWith('/build/')) {
        event.respondWith(openFile(event.request));
    }
});

scope.addEventListener('sync', (event) => {
    if (event.tag !== SYNC_TAG) {
        return;
    }

    event.waitUntil(
        synchronize().then((result) => {
            // A rejected sync makes the browser try again later.
            if (result.state === 'offline' || result.state === 'failed') {
                throw new Error('Envio adiado');
            }
        }),
    );
});
