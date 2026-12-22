import { Head, Link, router, useForm } from '@inertiajs/react';
import { Ban, CalendarPlus, ChevronLeft, ChevronRight } from 'lucide-react';
import { useState } from 'react';
import { ConfirmAction } from '@/components/vetor-smart/confirm-action';
import { EmptyState } from '@/components/vetor-smart/empty-state';
import { Field, selectClass } from '@/components/vetor-smart/field';
import { PageHeader } from '@/components/vetor-smart/page-header';
import { StatusPill, statusTone } from '@/components/vetor-smart/status-pill';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Dialog, DialogContent, DialogDescription, DialogFooter, DialogHeader, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { index as agendaIndex, cancel as cancelAppointment, reschedule, slots as slotsRoute } from '@/routes/tenant/agenda';
import { destroy as destroyBlock, store as storeBlock } from '@/routes/tenant/agenda/blocks';
import { create as requestCreate, index as requestsIndex, schedule, show as requestShow } from '@/routes/tenant/requests';
import { ConfirmationBadge, type CustomerConfirmation } from '@/components/vetor-smart/confirmation-badge';

type Appointment = {
    id: number;
    request_id: number;
    date: string;
    time: string;
    ends: string;
    professional: string | null;
    customer: string | null;
    service: string | null;
    status: string;
    status_label: string;
    can_change: boolean;
    starts_at: string;
    confirmation: CustomerConfirmation;
};

type Block = { id: number; date: string; time: string; ends: string; professional: string | null; reason: string | null };

type Props = {
    view: 'day' | 'week' | 'month';
    date: string;
    today: string;
    range: { from: string; to: string };
    appointments: Appointment[];
    blocks: Block[];
    professionals: { id: number; name: string }[];
    openRequests: { id: number; label: string; service_id: number }[];
};

const viewLabels = { day: 'Dia', week: 'Semana', month: 'Mês' } as const;

const dayFormatter = new Intl.DateTimeFormat('pt-BR', { weekday: 'long', day: 'numeric', month: 'long', timeZone: 'UTC' });
const shortDayFormatter = new Intl.DateTimeFormat('pt-BR', { day: 'numeric', month: 'short', timeZone: 'UTC' });
const monthFormatter = new Intl.DateTimeFormat('pt-BR', { month: 'long', year: 'numeric', timeZone: 'UTC' });

const weekdays = ['Seg', 'Ter', 'Qua', 'Qui', 'Sex', 'Sáb', 'Dom'];

/** Entries shown inside a day of the month grid; the others stay behind "mais N", which opens the day. */
const MONTH_ENTRIES = 3;

/** Calendar days travel as YYYY-MM-DD. They are read as UTC so the viewer's time zone never shifts the day. */
function formatDay(date: string): string {
    return dayFormatter.format(new Date(`${date}T00:00:00Z`));
}

function rangeTitle(view: Props['view'], range: Props['range']): string {
    const from = new Date(`${range.from}T00:00:00Z`);

    if (view === 'day') {
        return dayFormatter.format(from);
    }

    return view === 'month' ? monthFormatter.format(from) : `${shortDayFormatter.format(from)} a ${shortDayFormatter.format(new Date(`${range.to}T00:00:00Z`))}`;
}

/** Position of a day in a week that starts on Monday (0 to 6). */
function weekdayIndex(date: string): number {
    return (new Date(`${date}T00:00:00Z`).getUTCDay() + 6) % 7;
}

function shiftDate(date: string, view: Props['view'], direction: 1 | -1): string {
    const value = new Date(`${date}T00:00:00Z`);

    if (view === 'day') {
        value.setUTCDate(value.getUTCDate() + direction);
    } else if (view === 'week') {
        value.setUTCDate(value.getUTCDate() + 7 * direction);
    } else {
        // From the 1st, so that the 31st never skips a shorter month.
        value.setUTCDate(1);
        value.setUTCMonth(value.getUTCMonth() + direction);
    }

    return value.toISOString().slice(0, 10);
}

function daysBetween(from: string, to: string): string[] {
    const days: string[] = [];
    const cursor = new Date(`${from}T00:00:00Z`);
    const end = new Date(`${to}T00:00:00Z`);

    while (cursor <= end) {
        days.push(cursor.toISOString().slice(0, 10));
        cursor.setUTCDate(cursor.getUTCDate() + 1);
    }

    return days;
}

export default function AgendaIndex({ view, date, today, range, appointments, blocks, professionals, openRequests }: Props) {
    const [openId, setOpenId] = useState<number | null>(null);
    const [bookingOpen, setBookingOpen] = useState(false);
    const [blockingOpen, setBlockingOpen] = useState(false);
    const [slots, setSlots] = useState<string[]>([]);
    const [slotsMessage, setSlotsMessage] = useState<string | null>(null);

    const booking = useForm<Record<string, string>>({ request_id: '', professional_id: '', date: date, time: '' });
    const blocking = useForm<Record<string, string>>({ professional_id: '', date: date, start: '', end: '', reason: '' });

    const navigate = (nextView: Props['view'], nextDate?: string) => {
        router.get(agendaIndex.url(), nextDate === undefined ? { view: nextView } : { view: nextView, date: nextDate }, { preserveState: true, replace: true });
    };

    const loadSlots = async (requestId: string, professionalId: string, day: string) => {
        setSlots([]);
        setSlotsMessage(null);

        if (!requestId || !professionalId || !day) {
            return;
        }

        const query = new URLSearchParams({ request_id: requestId, professional_id: professionalId, date: day });
        const response = await fetch(`${slotsRoute.url()}?${query.toString()}`, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

        if (!response.ok) {
            setSlotsMessage('Não foi possível consultar os horários.');
            return;
        }

        const payload: { slots: string[] } = await response.json();
        setSlots(payload.slots);
        setSlotsMessage(payload.slots.length === 0 ? 'Sem horários livres neste dia.' : null);
    };

    const days = daysBetween(range.from, range.to);
    const appointmentsByDay = (day: string) => appointments.filter((appointment) => appointment.date === day);
    const blocksByDay = (day: string) => blocks.filter((block) => block.date === day);
    const isEmpty = (day: string) => appointmentsByDay(day).length === 0 && blocksByDay(day).length === 0;
    // Read from the current list, so the details follow a reload and close when the visit leaves the period.
    const opened = appointments.find((appointment) => appointment.id === openId) ?? null;

    return (
        <>
            <Head title="Agenda" />

            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title="Agenda"
                    description="Toque em um compromisso para ver os detalhes, remarcar ou cancelar."
                    action={
                        <div className="flex flex-wrap gap-2">
                            <Button type="button" variant="outline" className="h-11 sm:h-10" onClick={() => setBlockingOpen(true)}>
                                <Ban aria-hidden="true" /> Bloquear horário
                            </Button>
                            <Button type="button" className="h-11 bg-vs-blue text-white hover:bg-vs-blue-hover sm:h-10" onClick={() => setBookingOpen(true)}>
                                <CalendarPlus aria-hidden="true" /> Agendar
                            </Button>
                        </div>
                    }
                />

                <div className="flex flex-wrap items-center justify-between gap-3">
                    <div className="flex items-center gap-1">
                        <Button type="button" variant="outline" size="icon" className="size-11 sm:size-10" aria-label="Período anterior" onClick={() => navigate(view, shiftDate(date, view, -1))}>
                            <ChevronLeft aria-hidden="true" />
                        </Button>
                        <Button type="button" variant="outline" size="icon" className="size-11 sm:size-10" aria-label="Próximo período" onClick={() => navigate(view, shiftDate(date, view, 1))}>
                            <ChevronRight aria-hidden="true" />
                        </Button>
                        <Button type="button" variant="outline" className="h-11 sm:h-10" onClick={() => navigate(view)}>Hoje</Button>
                        <p aria-live="polite" className="ml-2 text-base font-semibold text-vs-text first-letter:uppercase">{rangeTitle(view, range)}</p>
                    </div>
                    <div role="group" aria-label="Visualização" className="grid w-full grid-cols-3 rounded-md border border-vs-border bg-card p-1 sm:w-auto">
                        {(Object.keys(viewLabels) as (keyof typeof viewLabels)[]).map((option) => (
                            <button
                                key={option}
                                type="button"
                                aria-pressed={view === option}
                                onClick={() => navigate(option, date)}
                                className={`min-h-9 rounded px-4 text-sm font-medium ${view === option ? 'bg-vs-blue text-white' : 'text-vs-muted hover:text-vs-text'}`}
                            >
                                {viewLabels[option]}
                            </button>
                        ))}
                    </div>
                </div>

                {view === 'month' && (
                    <Card className="hidden gap-0 overflow-hidden border-vs-border/70 p-0 shadow-sm md:block">
                        <div aria-hidden="true" className="grid grid-cols-7 border-b border-vs-border/70 bg-vs-surface text-center text-xs font-medium text-vs-muted">
                            {weekdays.map((weekday) => <span key={weekday} className="py-2">{weekday}</span>)}
                        </div>
                        <ol className="grid grid-cols-7 gap-px bg-vs-border/70">
                            {Array.from({ length: weekdayIndex(range.from) }, (_, index) => <li key={`before-${index}`} aria-hidden="true" className="bg-vs-surface" />)}
                            {days.map((day) => {
                                const visits = appointmentsByDay(day);
                                const dayBlocks = blocksByDay(day);

                                return (
                                    <li key={day} className="flex min-h-28 min-w-0 flex-col gap-1 bg-card p-1.5">
                                        <button
                                            type="button"
                                            onClick={() => navigate('day', day)}
                                            aria-label={`Abrir ${formatDay(day)}`}
                                            aria-current={day === today ? 'date' : undefined}
                                            className={`flex size-7 items-center justify-center rounded-full text-xs font-semibold tabular-nums ${day === today ? 'bg-vs-blue text-white' : 'text-vs-text hover:bg-vs-surface'}`}
                                        >
                                            {Number(day.slice(8))}
                                        </button>
                                        {visits.slice(0, MONTH_ENTRIES).map((appointment) => <AppointmentChip key={appointment.id} appointment={appointment} compact onOpen={setOpenId} />)}
                                        {visits.length > MONTH_ENTRIES && (
                                            <button type="button" onClick={() => navigate('day', day)} className="min-h-6 px-1.5 text-left text-xs font-medium text-vs-link hover:underline">
                                                mais {visits.length - MONTH_ENTRIES}
                                            </button>
                                        )}
                                        {dayBlocks.length > 0 && <p className="px-1.5 text-xs text-vs-muted">{dayBlocks.length === 1 ? '1 bloqueio' : `${dayBlocks.length} bloqueios`}</p>}
                                    </li>
                                );
                            })}
                            {Array.from({ length: 6 - weekdayIndex(range.to) }, (_, index) => <li key={`after-${index}`} aria-hidden="true" className="bg-vs-surface" />)}
                        </ol>
                    </Card>
                )}

                {days.every(isEmpty) && (
                    <div className={view === 'day' ? '' : 'md:hidden'}>
                        <EmptyState>Nenhum compromisso neste período.</EmptyState>
                    </div>
                )}

                {!(view === 'day' && isEmpty(date)) && (
                    <ol className={`grid gap-3 ${view === 'month' ? 'md:hidden' : ''} ${view === 'week' ? 'md:grid-cols-7 md:gap-2' : ''}`}>
                        {days.map((day) => (
                            <li
                                key={day}
                                // On a phone the list shows only days with something to do; the week grid keeps its seven columns.
                                className={`min-w-0 content-start gap-2 ${isEmpty(day) ? 'hidden md:grid' : 'grid'} ${view === 'week' ? 'md:min-h-64 md:rounded-xl md:border md:bg-card md:p-2' : ''} ${day === today ? 'md:border-vs-blue' : 'md:border-vs-border/70'}`}
                            >
                                {view !== 'day' && (
                                    <button
                                        type="button"
                                        onClick={() => navigate('day', day)}
                                        aria-label={`Abrir ${formatDay(day)}`}
                                        aria-current={day === today ? 'date' : undefined}
                                        className={`min-h-8 rounded px-1 text-left text-sm font-semibold hover:underline ${day === today ? 'text-vs-link' : 'text-vs-text'}`}
                                    >
                                        <span className="inline-block first-letter:uppercase md:hidden">{formatDay(day)}{day === today && ' · hoje'}</span>
                                        <span className="hidden md:inline">{weekdays[weekdayIndex(day)]} {Number(day.slice(8))}</span>
                                    </button>
                                )}
                                {appointmentsByDay(day).map((appointment) => <AppointmentChip key={appointment.id} appointment={appointment} onOpen={setOpenId} />)}
                                {blocksByDay(day).map((block) => (
                                    <div key={`block-${block.id}`} className="rounded-md border border-dashed border-vs-border bg-vs-surface p-2 text-sm text-vs-muted">
                                        <p className="font-medium tabular-nums">{block.time}–{block.ends} · Bloqueado</p>
                                        <p className="break-words">{[block.professional, block.reason].filter(Boolean).join(' · ')}</p>
                                        <ConfirmAction
                                            trigger={<button type="button" className="min-h-8 font-medium text-vs-danger hover:underline">Remover</button>}
                                            title="Remover bloqueio?"
                                            description="O período volta a aceitar agendamentos."
                                            confirmLabel="Remover"
                                            destructive
                                            onConfirm={() => router.delete(destroyBlock.url({ block: block.id }), { preserveScroll: true })}
                                        />
                                    </div>
                                ))}
                            </li>
                        ))}
                    </ol>
                )}

                <AppointmentDialog key={opened?.id ?? 'none'} appointment={opened} onClose={() => setOpenId(null)} />

                <Dialog open={bookingOpen} onOpenChange={setBookingOpen}>
                    <DialogContent className="max-h-[90dvh] overflow-y-auto">
                        <DialogHeader>
                            <DialogTitle>Agendar atendimento</DialogTitle>
                            <DialogDescription>Escolha uma solicitação já triada e um horário livre do profissional.</DialogDescription>
                        </DialogHeader>
                        {openRequests.length === 0 ? (
                            <div className="grid gap-3 text-sm text-vs-muted">
                                <p>Nenhuma solicitação aguardando horário. Faça a triagem de uma solicitação ou registre uma nova para agendar.</p>
                                <div className="flex flex-wrap gap-2">
                                    <Button asChild variant="outline" className="h-11 sm:h-10"><Link href={requestsIndex.url({ query: { status: 'requested' } })}>Ver solicitações novas</Link></Button>
                                    <Button asChild className="h-11 bg-vs-blue text-white hover:bg-vs-blue-hover sm:h-10"><Link href={requestCreate.url()}>Nova solicitação</Link></Button>
                                </div>
                            </div>
                        ) : (
                            <form
                                className="grid gap-4"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    booking.transform((data) => ({ professional_id: data.professional_id, starts_at: `${data.date} ${data.time}` }));
                                    booking.post(schedule.url({ serviceRequest: Number(booking.data.request_id) }), {
                                        preserveScroll: true,
                                        onSuccess: () => {
                                            setBookingOpen(false);
                                            setSlots([]);
                                            booking.reset();
                                        },
                                    });
                                }}
                            >
                                <Field id="booking_request" label="Solicitação">
                                    <select id="booking_request" value={booking.data.request_id} onChange={(event) => { booking.setData('request_id', event.target.value); void loadSlots(event.target.value, booking.data.professional_id, booking.data.date); }} className={selectClass} required>
                                        <option value="">Selecione</option>
                                        {openRequests.map((item) => (
                                            <option key={item.id} value={item.id}>{item.label}</option>
                                        ))}
                                    </select>
                                </Field>
                                <Field id="booking_professional" label="Profissional" error={booking.errors.professional_id}>
                                    <select id="booking_professional" value={booking.data.professional_id} onChange={(event) => { booking.setData('professional_id', event.target.value); void loadSlots(booking.data.request_id, event.target.value, booking.data.date); }} className={selectClass} required>
                                        <option value="">Selecione</option>
                                        {professionals.map((professional) => (
                                            <option key={professional.id} value={professional.id}>{professional.name}</option>
                                        ))}
                                    </select>
                                </Field>
                                <div className="grid gap-4 sm:grid-cols-2">
                                    <Field id="booking_date" label="Data">
                                        <Input id="booking_date" type="date" value={booking.data.date} onChange={(event) => { booking.setData('date', event.target.value); void loadSlots(booking.data.request_id, booking.data.professional_id, event.target.value); }} required />
                                    </Field>
                                    <Field id="booking_time" label="Horário" error={booking.errors.starts_at}>
                                        <Input id="booking_time" type="time" value={booking.data.time} onChange={(event) => booking.setData('time', event.target.value)} required />
                                    </Field>
                                </div>
                                <div className="grid gap-2">
                                    <p className="text-sm font-medium text-vs-text">Horários livres</p>
                                    {slotsMessage && <p className="text-sm text-vs-muted">{slotsMessage}</p>}
                                    <div className="flex flex-wrap gap-2">
                                        {slots.map((slot) => (
                                            <button
                                                key={slot}
                                                type="button"
                                                onClick={() => booking.setData('time', slot)}
                                                aria-pressed={booking.data.time === slot}
                                                className={`min-h-10 rounded-md border px-3 text-sm ${booking.data.time === slot ? 'border-vs-blue bg-vs-blue text-white' : 'border-input bg-card text-vs-text'}`}
                                            >
                                                {slot}
                                            </button>
                                        ))}
                                    </div>
                                </div>
                                <div>
                                    <Button type="submit" disabled={booking.processing} className="h-11 bg-vs-blue text-white hover:bg-vs-blue-hover sm:h-10">Agendar</Button>
                                </div>
                            </form>
                        )}
                    </DialogContent>
                </Dialog>

                <Dialog open={blockingOpen} onOpenChange={setBlockingOpen}>
                    <DialogContent className="max-h-[90dvh] overflow-y-auto">
                        <DialogHeader>
                            <DialogTitle>Bloquear horário</DialogTitle>
                            <DialogDescription>O profissional deixa de receber agendamentos neste período.</DialogDescription>
                        </DialogHeader>
                        <form
                            className="grid gap-4"
                            onSubmit={(event) => {
                                event.preventDefault();
                                blocking.transform((data) => ({
                                    professional_id: data.professional_id,
                                    starts_at: `${data.date} ${data.start}`,
                                    ends_at: `${data.date} ${data.end}`,
                                    reason: data.reason,
                                }));
                                blocking.post(storeBlock.url(), { preserveScroll: true, onSuccess: () => { setBlockingOpen(false); blocking.reset(); } });
                            }}
                        >
                            <Field id="block_professional" label="Profissional" error={blocking.errors.professional_id}>
                                <select id="block_professional" value={blocking.data.professional_id} onChange={(event) => blocking.setData('professional_id', event.target.value)} className={selectClass} required>
                                    <option value="">Selecione</option>
                                    {professionals.map((professional) => (
                                        <option key={professional.id} value={professional.id}>{professional.name}</option>
                                    ))}
                                </select>
                            </Field>
                            <div className="grid gap-4 sm:grid-cols-3">
                                <Field id="block_date" label="Data">
                                    <Input id="block_date" type="date" value={blocking.data.date} onChange={(event) => blocking.setData('date', event.target.value)} required />
                                </Field>
                                <Field id="block_start" label="Início" error={blocking.errors.starts_at}>
                                    <Input id="block_start" type="time" value={blocking.data.start} onChange={(event) => blocking.setData('start', event.target.value)} required />
                                </Field>
                                <Field id="block_end" label="Fim" error={blocking.errors.ends_at}>
                                    <Input id="block_end" type="time" value={blocking.data.end} onChange={(event) => blocking.setData('end', event.target.value)} required />
                                </Field>
                            </div>
                            <Field id="block_reason" label="Motivo (opcional)" error={blocking.errors.reason}>
                                <Input id="block_reason" value={blocking.data.reason} onChange={(event) => blocking.setData('reason', event.target.value)} maxLength={120} />
                            </Field>
                            <div>
                                <Button type="submit" disabled={blocking.processing} className="h-11 bg-vs-blue text-white hover:bg-vs-blue-hover sm:h-10">Bloquear</Button>
                            </div>
                        </form>
                    </DialogContent>
                </Dialog>
            </div>
        </>
    );
}

/** One visit on the calendar. The colour repeats the status, which is always written or announced. */
function AppointmentChip({ appointment, compact = false, onOpen }: { appointment: Appointment; compact?: boolean; onOpen: (id: number) => void }) {
    const tone = statusTone(appointment.status);

    if (compact) {
        return (
            <button type="button" onClick={() => onOpen(appointment.id)} className={`min-h-6 truncate rounded px-1.5 text-left text-xs font-medium hover:brightness-95 ${tone}`}>
                <span className="tabular-nums">{appointment.time}</span> {appointment.customer ?? appointment.service ?? 'Atendimento'}
                <span className="sr-only"> · {appointment.status_label}</span>
            </button>
        );
    }

    return (
        <button type="button" onClick={() => onOpen(appointment.id)} className="grid min-w-0 gap-1 rounded-md border border-vs-border/70 bg-card p-3 text-left text-sm shadow-xs transition-colors hover:border-vs-blue md:p-2">
            <span className="font-semibold tabular-nums text-vs-text">{appointment.time}–{appointment.ends}</span>
            <span className="break-words font-medium text-vs-text">{appointment.customer ?? '—'}</span>
            <span className="break-words text-vs-muted">{[appointment.service ?? 'Serviço', appointment.professional].filter(Boolean).join(' · ')}</span>
            <StatusPill status={appointment.status} label={appointment.status_label} />
            <ConfirmationBadge confirmation={appointment.confirmation} />
        </button>
    );
}

/** Details of a visit, with the actions it still accepts. */
function AppointmentDialog({ appointment, onClose }: { appointment: Appointment | null; onClose: () => void }) {
    const [moving, setMoving] = useState(false);

    if (appointment === null) {
        return null;
    }

    return (
        <Dialog open onOpenChange={(open) => !open && onClose()}>
            <DialogContent>
                <DialogHeader>
                    <DialogTitle>{appointment.service ?? 'Atendimento'}</DialogTitle>
                    <DialogDescription className="first-letter:uppercase">{formatDay(appointment.date)}, das {appointment.time} às {appointment.ends}</DialogDescription>
                </DialogHeader>
                <div className="flex flex-wrap gap-2">
                    <StatusPill status={appointment.status} label={appointment.status_label} />
                    <ConfirmationBadge confirmation={appointment.confirmation} />
                </div>
                <dl className="grid gap-3 text-sm sm:grid-cols-2">
                    <div><dt className="text-vs-muted">Cliente</dt><dd className="font-medium text-vs-text">{appointment.customer ?? '—'}</dd></div>
                    <div><dt className="text-vs-muted">Profissional</dt><dd className="font-medium text-vs-text">{appointment.professional ?? '—'}</dd></div>
                </dl>
                {moving && <RescheduleForm appointmentId={appointment.id} current={appointment.starts_at} onDone={onClose} />}
                <div className="flex flex-wrap items-center gap-2">
                    <Button asChild className="h-11 bg-vs-blue text-white hover:bg-vs-blue-hover sm:h-10"><Link href={requestShow.url({ serviceRequest: appointment.request_id })}>Abrir solicitação</Link></Button>
                    {appointment.can_change && (
                        <>
                            {!moving && <Button type="button" variant="outline" className="h-11 sm:h-10" onClick={() => setMoving(true)}>Remarcar</Button>}
                            <CancelAppointment appointmentId={appointment.id} onDone={onClose} />
                        </>
                    )}
                </div>
            </DialogContent>
        </Dialog>
    );
}

/**
 * A refused reschedule (occupied slot, outside working hours) is answered with a JSON validation error, so the
 * message is shown next to the field and the operator sees why the visit did not move. A saved change reloads the agenda.
 */
function RescheduleForm({ appointmentId, current, onDone }: { appointmentId: number; current: string; onDone: () => void }) {
    const [startsAt, setStartsAt] = useState(current.replace(' ', 'T'));
    const [error, setError] = useState<string | null>(null);
    const [sending, setSending] = useState(false);

    const submit = async (event: React.FormEvent) => {
        event.preventDefault();
        setError(null);
        setSending(true);

        try {
            const response = await fetch(reschedule.url({ appointment: appointmentId }), {
                method: 'PATCH',
                credentials: 'same-origin',
                headers: {
                    Accept: 'application/json',
                    'Content-Type': 'application/json',
                    'X-XSRF-TOKEN': xsrfToken(),
                },
                body: JSON.stringify({ starts_at: startsAt.replace('T', ' ') }),
            });

            if (response.ok) {
                router.reload();
                onDone();

                return;
            }

            if (response.status === 422) {
                const data = (await response.json()) as { errors?: Record<string, string[]>; message?: string };
                setError(Object.values(data.errors ?? {})[0]?.[0] ?? data.message ?? 'Não foi possível remarcar.');

                return;
            }

            setError(`Não foi possível remarcar agora (resposta ${response.status}). Tente novamente.`);
        } finally {
            setSending(false);
        }
    };

    return (
        <form className="flex flex-wrap items-end gap-2" onSubmit={submit}>
            <Input
                type="datetime-local"
                value={startsAt}
                onChange={(event) => setStartsAt(event.target.value)}
                aria-label="Nova data e horário"
                aria-invalid={error !== null}
                aria-describedby={error ? `reschedule-error-${appointmentId}` : undefined}
                required
                className="h-10 w-auto"
            />
            <Button type="submit" size="sm" variant="outline" disabled={sending} className="h-10">Confirmar novo horário</Button>
            {error && (
                <p id={`reschedule-error-${appointmentId}`} role="alert" className="w-full text-sm text-vs-danger">
                    {error}
                </p>
            )}
        </form>
    );
}

function xsrfToken(): string {
    const match = document.cookie.match(/(?:^|; )XSRF-TOKEN=([^;]*)/);

    return match ? decodeURIComponent(match[1]) : '';
}

/**
 * Cancellation needs a written reason. The dialog does not submit until the reason is filled,
 * and the server refuses an empty one too, so no cancellation happens silently.
 */
function CancelAppointment({ appointmentId, onDone }: { appointmentId: number; onDone: () => void }) {
    const [open, setOpen] = useState(false);
    const form = useForm<Record<string, string>>({ reason: '' });

    return (
        <Dialog open={open} onOpenChange={setOpen}>
            <DialogTrigger asChild>
                <button type="button" className="min-h-11 px-3 text-sm font-medium text-vs-danger hover:underline sm:min-h-10">Cancelar agendamento</button>
            </DialogTrigger>
            <DialogContent>
                <form
                    onSubmit={(event) => {
                        event.preventDefault();
                        form.post(cancelAppointment.url({ appointment: appointmentId }), {
                            preserveScroll: true,
                            onSuccess: () => {
                                setOpen(false);
                                form.reset();
                                onDone();
                            },
                        });
                    }}
                    className="grid gap-4"
                >
                    <DialogHeader>
                        <DialogTitle>Cancelar agendamento?</DialogTitle>
                        <DialogDescription>A solicitação volta para a triagem e pode ser agendada novamente. O motivo fica registrado no histórico.</DialogDescription>
                    </DialogHeader>
                    <Field id={`cancel-reason-${appointmentId}`} label="Motivo do cancelamento" error={form.errors.reason}>
                        <textarea
                            id={`cancel-reason-${appointmentId}`}
                            rows={3}
                            maxLength={500}
                            required
                            value={form.data.reason}
                            onChange={(event) => form.setData('reason', event.target.value)}
                            aria-invalid={form.errors.reason ? true : undefined}
                            className="w-full rounded-md border border-input bg-card p-3 text-sm text-vs-text focus-visible:ring-[3px] focus-visible:ring-vs-blue/30 focus-visible:outline-none"
                        />
                    </Field>
                    <DialogFooter>
                        <Button type="button" variant="outline" onClick={() => setOpen(false)}>Voltar</Button>
                        <Button type="submit" disabled={form.processing || form.data.reason.trim() === ''} className="bg-red-600 text-white hover:bg-red-700">Cancelar agendamento</Button>
                    </DialogFooter>
                </form>
            </DialogContent>
        </Dialog>
    );
}
