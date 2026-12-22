import { forgetDay, putCheck, readQueue, saveDay } from './store';
import type { FieldDay, QueuedCheck } from './types';

/** Tag of the background sync, on browsers that have it (Chrome on Android). */
export const SYNC_TAG = 'campo-registros';

export type SyncOutcome =
    | { state: 'ok' }
    | { state: 'offline' }
    | { state: 'signed-out' }
    | { state: 'refused'; message: string }
    | { state: 'failed' };

const TIMEOUT_MS = 20_000;

async function request(
    url: string,
    init: {
        method?: string;
        body?: string;
        headers?: Record<string, string>;
    } = {},
): Promise<Response> {
    return fetch(url, {
        ...init,
        credentials: 'same-origin',
        cache: 'no-store',
        signal: AbortSignal.timeout(TIMEOUT_MS),
        headers: {
            Accept: 'application/json',
            'X-Requested-With': 'XMLHttpRequest',
            ...init.headers,
        },
    });
}

async function messageOf(response: Response): Promise<string> {
    const body: unknown = await response.json().catch(() => null);
    const message =
        body !== null && typeof body === 'object' && 'message' in body
            ? body.message
            : null;

    return typeof message === 'string' && message !== ''
        ? message
        : 'O servidor recusou este registro.';
}

async function fetchDay(): Promise<FieldDay | SyncOutcome> {
    const response = await request('/campo/dados');

    if (response.ok) {
        return (await response.json()) as FieldDay;
    }

    if (response.status === 401) {
        return { state: 'signed-out' };
    }

    if (response.status === 402 || response.status === 403) {
        await forgetDay();

        return { state: 'refused', message: await messageOf(response) };
    }

    return { state: 'failed' };
}

function send(item: QueuedCheck, day: FieldDay): Promise<Response> {
    return request(`/campo/atendimentos/${item.appointment_id}/registros`, {
        method: 'POST',
        headers: {
            'Content-Type': 'application/json',
            'X-CSRF-TOKEN': day.csrf_token,
        },
        body: JSON.stringify({
            client_uuid: item.uuid,
            type: item.type,
            outcome: item.outcome,
            note: item.note,
            occurred_at: item.occurred_at,
            sent_at: new Date().toISOString(),
            latitude: item.latitude,
            longitude: item.longitude,
            accuracy_meters: item.accuracy_meters,
        }),
    });
}

/**
 * Renew the session, deliver the queue in the order it was recorded and keep the updated day. The day comes first
 * because it brings a valid CSRF token: after hours offline the old one has expired. A record leaves the queue only
 * after the server confirmed it, and sending it twice is harmless (the server knows its uuid).
 */
async function deliver(): Promise<SyncOutcome> {
    const day = await fetchDay();

    if ('state' in day) {
        return day;
    }

    await saveDay(day, []);

    const delivered: string[] = [];
    let stopped: SyncOutcome | null = null;
    const queue = (await readQueue()).filter(
        (item) => item.owner_key === day.owner_key && item.error === null,
    );

    for (const item of queue) {
        if (item.hold_until > Date.now()) {
            break;
        }

        // In order on purpose: a check-out only makes sense after its check-in.
        const response = await send(item, day);

        if (response.ok) {
            delivered.push(item.uuid);
        } else if ([403, 404, 409, 422].includes(response.status)) {
            await putCheck({ ...item, error: await messageOf(response) });
        } else {
            stopped = {
                state: response.status === 401 ? 'signed-out' : 'failed',
            };
            break;
        }
    }

    if (delivered.length > 0) {
        const updated = await fetchDay();

        if (!('state' in updated)) {
            await saveDay(updated, delivered);
        }
    }

    return stopped ?? { state: 'ok' };
}

/**
 * One delivery at a time across the page, other tabs and the service worker.
 */
export async function synchronize(): Promise<SyncOutcome> {
    const attempt = async (): Promise<SyncOutcome> => {
        try {
            return await deliver();
        } catch {
            // fetch only rejects when there is no answer: no connection, or one too weak.
            return { state: 'offline' };
        }
    };

    return 'locks' in navigator
        ? navigator.locks.request('campo-sync', attempt)
        : attempt();
}
