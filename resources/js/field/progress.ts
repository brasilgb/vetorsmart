import type { FieldAppointment, Outcome, QueuedCheck } from './types';

export type CheckView = {
    at: string;
    outcome: Outcome | null;
    conflict: string | null;
    /** Still only on the phone. */
    waiting: boolean;
};

export type Stage = 'todo' | 'working' | 'left' | 'closed';

export type Progress = {
    checkIn: CheckView | null;
    checkOut: CheckView | null;
    stage: Stage;
    label: string;
};

const outcomeLabels: Record<Outcome, string> = {
    completed: 'Concluído',
    not_performed: 'Não realizado',
    pending: 'Ficou pendente',
};

export const localTime = (iso: string): string =>
    new Date(iso).toLocaleTimeString('pt-BR', {
        hour: '2-digit',
        minute: '2-digit',
    });

/** Day of the phone as Y-m-d, which keeps moving while there is no connection. */
export function phoneDay(offset = 0): string {
    const date = new Date();
    date.setDate(date.getDate() + offset);

    return [
        date.getFullYear(),
        String(date.getMonth() + 1).padStart(2, '0'),
        String(date.getDate()).padStart(2, '0'),
    ].join('-');
}

/** What the server knows plus what is still in the queue of the phone. */
export function progressOf(
    appointment: FieldAppointment,
    queue: QueuedCheck[],
): Progress {
    const view = (type: QueuedCheck['type']): CheckView | null => {
        const known = appointment[type];

        if (known) {
            return { ...known, waiting: false };
        }

        const queued = queue.find(
            (item) =>
                item.appointment_id === appointment.id &&
                item.type === type &&
                item.error === null,
        );

        return queued
            ? {
                  at: localTime(queued.occurred_at),
                  outcome: queued.outcome,
                  conflict: null,
                  waiting: true,
              }
            : null;
    };

    const checkIn = view('check_in');
    const checkOut = view('check_out');

    if (checkOut) {
        return {
            checkIn,
            checkOut,
            stage: 'left',
            label: checkOut.outcome
                ? outcomeLabels[checkOut.outcome]
                : 'Check-out feito',
        };
    }

    if (appointment.status !== 'scheduled') {
        return {
            checkIn,
            checkOut,
            stage: 'closed',
            label: appointment.status_label,
        };
    }

    return checkIn
        ? { checkIn, checkOut, stage: 'working', label: 'Em atendimento' }
        : { checkIn, checkOut, stage: 'todo', label: 'A fazer' };
}
