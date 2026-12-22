import {
    ArrowLeft,
    CloudUpload,
    MapPin,
    MessageCircle,
    Navigation,
    Phone,
    TriangleAlert,
} from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { CheckSheet } from './check-sheet';
import { phoneDay, progressOf, type CheckView } from './progress';
import { StagePill } from './stage-pill';
import type { CheckType, FieldAppointment } from './types';
import type { Field } from './use-field';

const actionClass =
    'flex min-h-16 flex-col items-center justify-center gap-1 rounded-xl border border-vs-border bg-white p-2 text-center text-sm font-medium text-vs-text focus-visible:ring-[3px] focus-visible:ring-vs-blue/30 focus-visible:outline-none';

function CheckLine({ label, check }: { label: string; check: CheckView }) {
    return (
        <li className="grid gap-1">
            <p className="flex flex-wrap items-center gap-x-2">
                <span className="font-medium">
                    {label} às {check.at}
                </span>
                {check.waiting && (
                    <span className="inline-flex items-center gap-1 text-sm text-vs-ink-orange">
                        <CloudUpload className="size-4" aria-hidden />{' '}
                        aguardando envio
                    </span>
                )}
            </p>
            {check.conflict && (
                <p className="flex gap-2 rounded-lg bg-vs-tint-orange p-2 text-sm text-vs-ink-orange">
                    <TriangleAlert
                        className="mt-0.5 size-4 shrink-0"
                        aria-hidden
                    />
                    <span>
                        Registro guardado, mas o pedido não mudou:{' '}
                        {check.conflict} Fale com o escritório.
                    </span>
                </p>
            )}
        </li>
    );
}

export function AppointmentScreen({
    appointment,
    field,
    onBack,
}: {
    appointment: FieldAppointment;
    field: Field;
    onBack: () => void;
}) {
    const [mode, setMode] = useState<CheckType | null>(null);
    const progress = progressOf(appointment, field.queue);
    const isFuture = appointment.date > phoneDay();

    return (
        <div className="mx-auto flex min-h-dvh max-w-lg flex-col">
            <header className="sticky top-0 z-10 flex items-center gap-1 border-b border-vs-border bg-vs-surface px-2 pt-[env(safe-area-inset-top)]">
                <button
                    type="button"
                    onClick={onBack}
                    className="flex h-14 items-center gap-2 px-2 font-medium text-vs-link"
                >
                    <ArrowLeft className="size-5" aria-hidden /> Meu dia
                </button>
            </header>

            <main className="grid flex-1 content-start gap-4 p-4">
                <div className="grid gap-1">
                    <div className="flex items-center justify-between gap-3">
                        <p className="font-medium text-vs-muted">
                            {appointment.time} às {appointment.ends}
                        </p>
                        <StagePill progress={progress} />
                    </div>
                    <h1 className="text-2xl font-bold break-words">
                        {appointment.customer ?? 'Cliente'}
                    </h1>
                    <p className="text-vs-muted">{appointment.title}</p>
                </div>

                <div className="grid auto-cols-fr grid-flow-col gap-2">
                    {appointment.route_url && (
                        <a
                            href={appointment.route_url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className={actionClass}
                        >
                            <Navigation
                                className="size-5 text-vs-blue"
                                aria-hidden
                            />
                            Abrir rota
                        </a>
                    )}
                    {appointment.whatsapp_url && progress.stage === 'todo' && (
                        <a
                            href={appointment.whatsapp_url}
                            target="_blank"
                            rel="noopener noreferrer"
                            className={actionClass}
                        >
                            <MessageCircle
                                className="size-5 text-vs-blue"
                                aria-hidden
                            />
                            Estou a caminho
                        </a>
                    )}
                    {appointment.phone && (
                        <a
                            href={`tel:${appointment.phone}`}
                            className={actionClass}
                        >
                            <Phone
                                className="size-5 text-vs-blue"
                                aria-hidden
                            />
                            Ligar
                        </a>
                    )}
                </div>

                <section className="grid gap-3 rounded-xl border border-vs-border bg-white p-4">
                    <div className="flex gap-2">
                        <MapPin
                            className="mt-0.5 size-5 shrink-0 text-vs-muted"
                            aria-hidden
                        />
                        <p className="break-words">
                            {appointment.address ??
                                'Endereço não cadastrado. Confirme com o escritório.'}
                        </p>
                    </div>
                    {appointment.description && (
                        <div>
                            <h2 className="text-sm font-medium text-vs-muted">
                                Pedido do cliente
                            </h2>
                            <p className="break-words whitespace-pre-line">
                                {appointment.description}
                            </p>
                        </div>
                    )}
                </section>

                {(progress.checkIn || progress.checkOut) && (
                    <section className="rounded-xl border border-vs-border bg-white p-4">
                        <h2 className="sr-only">Registros</h2>
                        <ul className="grid gap-3">
                            {progress.checkIn && (
                                <CheckLine
                                    label="Check-in"
                                    check={progress.checkIn}
                                />
                            )}
                            {progress.checkOut && (
                                <CheckLine
                                    label="Check-out"
                                    check={progress.checkOut}
                                />
                            )}
                        </ul>
                    </section>
                )}
            </main>

            {(progress.stage === 'todo' || progress.stage === 'working') && (
                <footer className="sticky bottom-0 border-t border-vs-border bg-white p-4 pb-[max(1rem,env(safe-area-inset-bottom))]">
                    {isFuture ? (
                        <p className="text-center text-sm text-vs-muted">
                            O check-in abre no dia do atendimento.
                        </p>
                    ) : (
                        <Button
                            type="button"
                            className="h-14 w-full bg-vs-blue text-base text-white hover:bg-vs-blue-hover"
                            onClick={() =>
                                setMode(
                                    progress.stage === 'todo'
                                        ? 'check_in'
                                        : 'check_out',
                                )
                            }
                        >
                            {progress.stage === 'todo'
                                ? 'Fazer check-in'
                                : 'Fazer check-out'}
                        </Button>
                    )}
                </footer>
            )}

            {/* Mounted only while open: a sheet still closing would swallow the next tap. */}
            {mode && (
                <CheckSheet
                    appointment={appointment}
                    mode={mode}
                    onClose={() => setMode(null)}
                    onConfirm={(outcome, note) => {
                        void field.record({
                            appointment,
                            type: mode,
                            outcome,
                            note,
                        });
                        setMode(null);
                    }}
                />
            )}
        </div>
    );
}
