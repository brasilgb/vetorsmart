import { useCallback, useEffect, useRef, useState } from 'react';
import { forgetDay, putCheck, readDay, readQueue, removeCheck } from './store';
import { SYNC_TAG, synchronize, type SyncOutcome } from './sync';
import type {
    CheckType,
    FieldAppointment,
    FieldDay,
    Outcome,
    QueuedCheck,
} from './types';

const LOCATION_TIMEOUT_MS = 12_000;
const REFRESH_MS = 60_000;

type Location = Pick<QueuedCheck, 'latitude' | 'longitude' | 'accuracy_meters'>;

const NO_LOCATION: Location = {
    latitude: null,
    longitude: null,
    accuracy_meters: null,
};

/** The position now, or none: a denied or slow location never stops the work. */
function locate(): Promise<Location> {
    if (!('geolocation' in navigator)) {
        return Promise.resolve(NO_LOCATION);
    }

    return new Promise((resolve) => {
        navigator.geolocation.getCurrentPosition(
            ({ coords }) =>
                resolve({
                    latitude: Number(coords.latitude.toFixed(6)),
                    longitude: Number(coords.longitude.toFixed(6)),
                    accuracy_meters: Math.round(coords.accuracy),
                }),
            () => resolve(NO_LOCATION),
            {
                enableHighAccuracy: true,
                timeout: LOCATION_TIMEOUT_MS,
                maximumAge: 30_000,
            },
        );
    });
}

async function requestBackgroundSync(): Promise<void> {
    const registration =
        await navigator.serviceWorker?.getRegistration('/campo');
    const manager = (
        registration as
            | (ServiceWorkerRegistration & {
                  sync?: { register(tag: string): Promise<void> };
              })
            | undefined
    )?.sync;

    // Not available on the iPhone: there the queue goes out while the app is open.
    await manager?.register(SYNC_TAG).catch(() => undefined);
}

export type NewCheck = {
    appointment: FieldAppointment;
    type: CheckType;
    outcome: Outcome | null;
    note: string | null;
};

export function useField() {
    const [day, setDay] = useState<FieldDay | null>(null);
    const [queue, setQueue] = useState<QueuedCheck[]>([]);
    const [outcome, setOutcome] = useState<SyncOutcome | null>(null);
    const [syncing, setSyncing] = useState(false);
    const [loaded, setLoaded] = useState(false);
    const running = useRef(false);
    const again = useRef(false);

    const reload = useCallback(async () => {
        const [savedDay, savedQueue] = await Promise.all([
            readDay(),
            readQueue(),
        ]);
        setDay(savedDay ?? null);
        setQueue(savedQueue);
        setLoaded(true);
    }, []);

    const sync = useCallback(async () => {
        if (running.current) {
            again.current = true;

            return;
        }

        running.current = true;
        setSyncing(true);

        do {
            again.current = false;
            setOutcome(await synchronize());
            await reload();
        } while (again.current);

        running.current = false;
        setSyncing(false);
    }, [reload]);

    useEffect(() => {
        const refresh = () => {
            if (document.visibilityState === 'visible') {
                void sync();
            }
        };

        void reload().then(sync);
        // Asks the browser not to discard the queue when the phone runs out of space.
        void navigator.storage?.persist?.();

        window.addEventListener('online', refresh);
        document.addEventListener('visibilitychange', refresh);
        const timer = window.setInterval(refresh, REFRESH_MS);

        return () => {
            window.removeEventListener('online', refresh);
            document.removeEventListener('visibilitychange', refresh);
            window.clearInterval(timer);
        };
    }, [reload, sync]);

    /** Saved on the phone first, with the time of the tap; the location is added when it arrives. */
    const record = async ({ appointment, type, outcome, note }: NewCheck) => {
        if (day === null) {
            return;
        }

        const item: QueuedCheck = {
            uuid: crypto.randomUUID(),
            owner_key: day.owner_key,
            appointment_id: appointment.id,
            customer: appointment.customer,
            type,
            outcome,
            note,
            occurred_at: new Date().toISOString(),
            ...NO_LOCATION,
            hold_until: Date.now() + LOCATION_TIMEOUT_MS + 2_000,
            error: null,
        };

        await putCheck(item);
        await reload();

        void locate()
            .then((location) =>
                putCheck({ ...item, ...location, hold_until: 0 }),
            )
            .then(requestBackgroundSync)
            .finally(() => void sync());
    };

    const retry = async (item: QueuedCheck) => {
        await putCheck({ ...item, error: null, hold_until: 0 });
        await sync();
    };

    const discard = async (item: QueuedCheck) => {
        await removeCheck(item.uuid);
        await reload();
    };

    const signOut = async () => {
        if (day === null) {
            return;
        }

        const response = await fetch('/logout', {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'X-CSRF-TOKEN': day.csrf_token,
            },
        }).catch(() => null);

        // 401 and 419: the session had already ended.
        if (response?.ok || [401, 419].includes(response?.status ?? 0)) {
            await forgetDay();
            window.location.assign('/login');
        }
    };

    const mine = queue.filter(
        (item) => day !== null && item.owner_key === day.owner_key,
    );

    return {
        day,
        queue: mine,
        outcome,
        syncing,
        loaded,
        sync,
        record,
        retry,
        discard,
        signOut,
    };
}

export type Field = ReturnType<typeof useField>;
