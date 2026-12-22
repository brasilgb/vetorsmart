import {
    ChevronRight,
    CloudOff,
    CloudUpload,
    LogOut,
    RefreshCw,
} from 'lucide-react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import {
    Sheet,
    SheetContent,
    SheetDescription,
    SheetHeader,
    SheetTitle,
} from '@/components/ui/sheet';
import { cn } from '@/lib/utils';
import { InstallCard } from './install-card';
import { localTime, phoneDay, progressOf } from './progress';
import { StagePill } from './stage-pill';
import type { FieldAppointment, FieldDay, QueuedCheck } from './types';
import type { Field } from './use-field';

const plural = (count: number, one: string, many: string) =>
    `${count} ${count === 1 ? one : many}`;

function SyncBar({ field, day }: { field: Field; day: FieldDay }) {
    const waiting = field.queue.filter((item) => item.error === null).length;
    const offline = field.outcome?.state === 'offline';
    const failed = field.outcome?.state === 'failed';
    const updated = localTime(day.synced_at);
    const text = [
        offline && 'Sem internet',
        failed && 'Servidor indisponível',
        waiting > 0 &&
            plural(
                waiting,
                'registro aguardando envio',
                'registros aguardando envio',
            ),
        waiting === 0 && `Atualizado às ${updated}`,
    ]
        .filter(Boolean)
        .join(' · ');

    return (
        <div
            className={cn(
                'flex items-center gap-2 rounded-xl py-1 pr-1 pl-3 text-sm',
                offline || failed || waiting > 0
                    ? 'bg-vs-tint-orange text-vs-ink-orange'
                    : 'text-vs-muted',
            )}
        >
            {offline ? (
                <CloudOff className="size-4 shrink-0" aria-hidden />
            ) : (
                waiting > 0 && (
                    <CloudUpload className="size-4 shrink-0" aria-hidden />
                )
            )}
            <p role="status" className="flex-1">
                {text}
            </p>
            <button
                type="button"
                onClick={() => void field.sync()}
                disabled={field.syncing}
                className="flex size-11 items-center justify-center rounded-lg"
                aria-label="Atualizar agora"
            >
                <RefreshCw
                    className={cn('size-5', field.syncing && 'animate-spin')}
                    aria-hidden
                />
            </button>
        </div>
    );
}

function RefusedCheck({ item, field }: { item: QueuedCheck; field: Field }) {
    return (
        <li className="grid gap-2 rounded-xl border border-vs-danger bg-vs-danger-soft p-4">
            <p className="font-medium text-vs-danger">
                {item.type === 'check_in' ? 'Check-in' : 'Check-out'} das{' '}
                {localTime(item.occurred_at)} não foi aceito
            </p>
            <p className="text-sm">
                {item.customer ? `${item.customer}: ` : ''}
                {item.error}
            </p>
            <div className="flex gap-2">
                <Button
                    type="button"
                    variant="outline"
                    className="h-11"
                    onClick={() => void field.retry(item)}
                >
                    Tentar de novo
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    className="h-11 text-vs-danger"
                    onClick={() => void field.discard(item)}
                >
                    Descartar
                </Button>
            </div>
        </li>
    );
}

function AppointmentList({
    title,
    items,
    queue,
    empty,
}: {
    title: string;
    items: FieldAppointment[];
    queue: QueuedCheck[];
    empty?: string;
}) {
    if (items.length === 0 && !empty) {
        return null;
    }

    return (
        <section className="grid gap-2">
            <h2 className="font-semibold">{title}</h2>
            {items.length === 0 ? (
                <p className="rounded-xl border border-dashed border-vs-border p-4 text-vs-muted">
                    {empty}
                </p>
            ) : (
                <ul className="grid gap-2">
                    {items.map((item) => {
                        const progress = progressOf(item, queue);

                        return (
                            <li key={item.id}>
                                <a
                                    href={`#${item.id}`}
                                    className="flex items-center gap-3 rounded-xl border border-vs-border bg-white p-4 focus-visible:ring-[3px] focus-visible:ring-vs-blue/30 focus-visible:outline-none"
                                >
                                    <span className="grid min-w-0 flex-1 gap-1">
                                        <span className="flex items-center justify-between gap-2">
                                            <span className="text-lg font-bold">
                                                {item.time}
                                            </span>
                                            <StagePill progress={progress} />
                                        </span>
                                        <span className="font-medium break-words">
                                            {item.customer ?? 'Cliente'}
                                        </span>
                                        <span className="text-sm text-vs-muted">
                                            {item.title}
                                        </span>
                                        {item.address && (
                                            <span className="truncate text-sm text-vs-muted">
                                                {item.address}
                                            </span>
                                        )}
                                        {item.awaiting_team && (
                                            <span className="text-sm text-vs-ink-orange">
                                                Horário ainda não confirmado
                                                pela equipe
                                            </span>
                                        )}
                                    </span>
                                    <ChevronRight
                                        className="size-5 shrink-0 text-vs-muted"
                                        aria-hidden
                                    />
                                </a>
                            </li>
                        );
                    })}
                </ul>
            )}
        </section>
    );
}

export function DayScreen({ field, day }: { field: Field; day: FieldDay }) {
    const [leaving, setLeaving] = useState(false);
    const today = phoneDay();
    const tomorrow = phoneDay(1);
    const refused = field.queue.filter((item) => item.error !== null);
    const waiting = field.queue.length;
    const offline = field.outcome?.state === 'offline';

    return (
        <div className="mx-auto flex min-h-dvh max-w-lg flex-col">
            <header className="flex items-start justify-between gap-3 bg-vs-ink px-4 pt-[max(1rem,env(safe-area-inset-top))] pb-4 text-white">
                <div className="min-w-0">
                    <h1 className="text-2xl font-bold">Meu dia</h1>
                    <p className="text-sm text-slate-300">
                        {new Date().toLocaleDateString('pt-BR', {
                            weekday: 'long',
                            day: 'numeric',
                            month: 'long',
                        })}
                    </p>
                    <p className="truncate text-sm text-slate-300">
                        {day.company}
                    </p>
                </div>
                {day.panel ? (
                    <a
                        href="/dashboard"
                        className="flex h-11 items-center px-2 text-sm font-medium"
                    >
                        Ir ao painel
                    </a>
                ) : (
                    <button
                        type="button"
                        onClick={() => setLeaving(true)}
                        className="flex h-11 items-center gap-2 px-2 text-sm font-medium"
                    >
                        <LogOut className="size-4" aria-hidden /> Sair
                    </button>
                )}
            </header>

            <main className="grid flex-1 content-start gap-5 p-4 pb-[max(1rem,env(safe-area-inset-bottom))]">
                <SyncBar field={field} day={day} />

                {field.outcome?.state === 'signed-out' && (
                    <div className="grid gap-3 rounded-xl bg-vs-tint-orange p-4 text-vs-ink-orange">
                        <p>
                            Sua sessão terminou. Seus registros estão guardados
                            neste celular; entre de novo para enviar.
                        </p>
                        <Button
                            asChild
                            className="h-12 bg-vs-blue text-white hover:bg-vs-blue-hover"
                        >
                            <a href="/login">Entrar</a>
                        </Button>
                    </div>
                )}

                {refused.length > 0 && (
                    <ul className="grid gap-2">
                        {refused.map((item) => (
                            <RefusedCheck
                                key={item.uuid}
                                item={item}
                                field={field}
                            />
                        ))}
                    </ul>
                )}

                {day.professional === null ? (
                    <p className="rounded-xl border border-dashed border-vs-border p-4 text-vs-muted">
                        Seu usuário ainda não está ligado a um profissional.
                        Peça ao responsável da empresa para liberar o acesso no
                        cadastro de Profissionais.
                    </p>
                ) : (
                    <>
                        <AppointmentList
                            title="Em aberto de outros dias"
                            items={day.appointments.filter(
                                (item) =>
                                    item.date < today &&
                                    progressOf(item, field.queue).stage ===
                                        'working',
                            )}
                            queue={field.queue}
                        />
                        <AppointmentList
                            title="Hoje"
                            items={day.appointments.filter(
                                (item) => item.date === today,
                            )}
                            queue={field.queue}
                            empty="Nenhum atendimento para hoje."
                        />
                        <AppointmentList
                            title="Amanhã"
                            items={day.appointments.filter(
                                (item) => item.date === tomorrow,
                            )}
                            queue={field.queue}
                            empty="Nenhum atendimento para amanhã."
                        />
                    </>
                )}

                <InstallCard />
            </main>

            <Sheet open={leaving} onOpenChange={setLeaving}>
                <SheetContent
                    side="bottom"
                    className="rounded-t-2xl pb-[max(1rem,env(safe-area-inset-bottom))]"
                >
                    <div className="mx-auto grid w-full max-w-lg gap-4">
                        <SheetHeader className="pb-0">
                            <SheetTitle className="text-lg">
                                Sair do aplicativo?
                            </SheetTitle>
                            <SheetDescription>
                                {offline
                                    ? 'Conecte-se à internet para sair.'
                                    : waiting > 0
                                      ? `${plural(waiting, 'registro ainda não foi enviado', 'registros ainda não foram enviados')}. Eles ficam neste celular e só seguem quando você entrar de novo aqui.`
                                      : 'A agenda é apagada deste celular.'}
                            </SheetDescription>
                        </SheetHeader>
                        <div className="px-4">
                            <Button
                                type="button"
                                disabled={offline}
                                className="h-14 w-full bg-vs-blue text-base text-white hover:bg-vs-blue-hover"
                                onClick={() => void field.signOut()}
                            >
                                Sair
                            </Button>
                        </div>
                    </div>
                </SheetContent>
            </Sheet>
        </div>
    );
}
