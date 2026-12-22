import type { FieldDay, QueuedCheck } from './types';

/**
 * Browser database of the field app, shared by the page and the service worker: the last day received and the queue
 * of records to send.
 */
const DATABASE = 'vetorsmart-campo';
const DAY_KEY = 'day';

function open(): Promise<IDBDatabase> {
    return new Promise((resolve, reject) => {
        const request = indexedDB.open(DATABASE, 1);

        request.onupgradeneeded = () => {
            request.result.createObjectStore('state');
            request.result.createObjectStore('queue', { keyPath: 'uuid' });
        };
        request.onsuccess = () => resolve(request.result);
        request.onerror = () =>
            reject(request.error ?? new Error('IndexedDB indisponível'));
    });
}

async function run<T>(
    stores: string[],
    mode: IDBTransactionMode,
    work: (transaction: IDBTransaction) => IDBRequest<T> | void,
): Promise<T | undefined> {
    const database = await open();

    try {
        return await new Promise<T | undefined>((resolve, reject) => {
            const transaction = database.transaction(stores, mode);
            const request = work(transaction);

            // Only after the transaction completes is the record safely on the phone.
            transaction.oncomplete = () => resolve(request?.result);
            transaction.onerror = () =>
                reject(transaction.error ?? new Error('Falha ao gravar'));
            transaction.onabort = () =>
                reject(transaction.error ?? new Error('Falha ao gravar'));
        });
    } finally {
        database.close();
    }
}

export const readDay = (): Promise<FieldDay | undefined> =>
    run<FieldDay>(['state'], 'readonly', (t) =>
        t.objectStore('state').get(DAY_KEY),
    );

/** Remove the customers' data from the phone. The queue stays: it is work not yet delivered. */
export const forgetDay = (): Promise<unknown> =>
    run(['state'], 'readwrite', (t) => {
        t.objectStore('state').delete(DAY_KEY);
    });

export async function readQueue(): Promise<QueuedCheck[]> {
    const items = await run<QueuedCheck[]>(['queue'], 'readonly', (t) =>
        t.objectStore('queue').getAll(),
    );

    return (items ?? []).sort((a, b) =>
        a.occurred_at.localeCompare(b.occurred_at),
    );
}

export const putCheck = (item: QueuedCheck): Promise<unknown> =>
    run(['queue'], 'readwrite', (t) => {
        t.objectStore('queue').put(item);
    });

export const removeCheck = (uuid: string): Promise<unknown> =>
    run(['queue'], 'readwrite', (t) => {
        t.objectStore('queue').delete(uuid);
    });

/**
 * Keep the day received and drop the records it already contains, at once, so the screen never shows a check-in
 * disappearing in between.
 */
export const saveDay = (day: FieldDay, delivered: string[]): Promise<unknown> =>
    run(['state', 'queue'], 'readwrite', (t) => {
        t.objectStore('state').put(day, DAY_KEY);
        delivered.forEach((uuid) => t.objectStore('queue').delete(uuid));
    });
