import { Head, Link, router } from '@inertiajs/react';
import { ChevronRight, SlidersHorizontal } from 'lucide-react';
import { useState } from 'react';
import { EmptyState } from '@/components/vetor-smart/empty-state';
import { PageHeader } from '@/components/vetor-smart/page-header';
import { StatusPill } from '@/components/vetor-smart/status-pill';
import { Pagination } from '@/components/vetor-smart/pagination';
import { selectClass } from '@/components/vetor-smart/field';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { index as requestsIndex, create, show } from '@/routes/tenant/requests';
import { show as customerShow } from '@/routes/tenant/customers';
import type { Paginator } from '@/types';

type Row = {
    id: number;
    customer: string | null;
    customer_id: number | null;
    service: string | null;
    priority: string;
    origin: string;
    origin_label: string;
    assignee: string | null;
    status: string;
    status_label: string;
    created_at: string;
};

type Props = {
    filters: { status: string; origem: string; responsavel: string; de: string; ate: string; data: string; sem_valor: string; parada: string };
    statuses: { value: string; label: string }[];
    origins: { value: string; label: string }[];
    assignees: { id: number; name: string }[];
    requests: Paginator<Row>;
};

/**
 * Origin of a request in the list. Requests from the Regional Portal get a badge, so the team spots them at a glance.
 */
export function OriginLabel({ origin, label }: { origin: string; label: string }) {
    if (origin === 'portal') {
        return <span className="inline-flex items-center whitespace-nowrap rounded-full border border-vs-blue/40 bg-vs-blue/10 px-2 py-0.5 text-xs font-medium text-vs-link">{label}</span>;
    }

    return <span className="text-vs-muted">{label}</span>;
}

export default function RequestsIndex({ filters, statuses, origins, assignees, requests }: Props) {
    const filter = (changes: Partial<Props['filters']>) => router.get(requestsIndex.url(), { ...filters, ...changes }, { preserveState: true, replace: true });
    const [showFilters, setShowFilters] = useState(false);
    const activeFilters = [filters.status, filters.origem, filters.responsavel, filters.de, filters.ate].filter(Boolean).length;
    // Filters that arrive from Meu Crescimento and have no field of their own: shown as removable chips.
    const chips: { label: string; clear: Partial<Props['filters']> }[] = [];

    if (filters.sem_valor === '1') {
        chips.push({ label: 'Concluídas sem valor registrado', clear: { sem_valor: '' } });
    }

    if (filters.parada === '1') {
        chips.push({ label: 'Sem movimentação recente', clear: { parada: '' } });
    }

    return (
        <>
            <Head title="Solicitações" />

            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <PageHeader
                    title="Solicitações"
                    description="Fluxo único: solicitação, triagem, agendamento, execução e conclusão."
                    action={<Button asChild className="bg-vs-blue text-white hover:bg-vs-blue-hover"><Link href={create.url()}>Nova solicitação</Link></Button>}
                />

                <Button type="button" variant="outline" className="h-11 w-full sm:hidden" aria-expanded={showFilters} aria-controls="filtros" onClick={() => setShowFilters(!showFilters)}>
                    <SlidersHorizontal aria-hidden="true" /> Filtros{activeFilters > 0 && ` (${activeFilters})`}
                </Button>

                <div id="filtros" className={`${showFilters ? 'grid' : 'hidden'} items-end gap-3 sm:grid sm:grid-cols-2 lg:grid-cols-[repeat(3,minmax(0,220px))_auto_auto]`}>
                    <select
                        value={filters.status}
                        aria-label="Situação"
                        className={selectClass}
                        onChange={(event) => filter({ status: event.target.value })}
                    >
                        <option value="">Todas as situações</option>
                        {statuses.map((status) => (
                            <option key={status.value} value={status.value}>{status.label}</option>
                        ))}
                    </select>
                    <select value={filters.origem} aria-label="Origem" className={selectClass} onChange={(event) => filter({ origem: event.target.value })}>
                        <option value="">Todas as origens</option>
                        {origins.map((origin) => (
                            <option key={origin.value} value={origin.value}>{origin.label}</option>
                        ))}
                    </select>
                    <select value={filters.responsavel} aria-label="Responsável" className={selectClass} onChange={(event) => filter({ responsavel: event.target.value })}>
                        <option value="">Todos os responsáveis</option>
                        <option value="meus">Atribuídas a mim</option>
                        <option value="nenhum">Sem responsável</option>
                        {assignees.map((member) => (
                            <option key={member.id} value={member.id}>{member.name}</option>
                        ))}
                    </select>
                    <label className="grid gap-1 text-xs text-vs-muted">
                        {filters.data === 'encerramento' ? 'Encerradas de' : 'Recebidas de'}
                        <input type="date" value={filters.de} max={filters.ate || undefined} onChange={(event) => filter({ de: event.target.value })} className={selectClass} />
                    </label>
                    <label className="grid gap-1 text-xs text-vs-muted">
                        até
                        <input type="date" value={filters.ate} min={filters.de || undefined} onChange={(event) => filter({ ate: event.target.value })} className={selectClass} />
                    </label>
                </div>

                {(chips.length > 0 || filters.data === 'encerramento') && (
                    <ul className="flex flex-wrap gap-2" aria-label="Filtros aplicados">
                        {filters.data === 'encerramento' && (
                            <li>
                                <button type="button" onClick={() => filter({ data: '' })} className="inline-flex items-center gap-1 rounded-full border border-vs-border bg-vs-surface px-3 py-1 text-xs text-vs-text hover:border-vs-blue">
                                    Período pela data de encerramento <span aria-hidden="true">×</span><span className="sr-only">(remover filtro)</span>
                                </button>
                            </li>
                        )}
                        {chips.map((chip) => (
                            <li key={chip.label}>
                                <button type="button" onClick={() => filter(chip.clear)} className="inline-flex items-center gap-1 rounded-full border border-vs-border bg-vs-surface px-3 py-1 text-xs text-vs-text hover:border-vs-blue">
                                    {chip.label} <span aria-hidden="true">×</span><span className="sr-only">(remover filtro)</span>
                                </button>
                            </li>
                        ))}
                    </ul>
                )}

                {requests.data.length === 0 ? (
                    <EmptyState>
                        {activeFilters > 0 || chips.length > 0 ? 'Nenhuma solicitação com estes filtros.' : 'Nenhuma solicitação ainda. Use “Nova solicitação” para registrar o primeiro atendimento.'}
                    </EmptyState>
                ) : (
                    <Card className="gap-0 overflow-hidden border-vs-border/70 py-0 shadow-sm">
                        <ul className="divide-y divide-vs-border/70 md:hidden">
                            {requests.data.map((item) => (
                                <li key={item.id}>
                                    <Link href={show.url({ serviceRequest: item.id })} className="flex items-center gap-3 p-4 active:bg-vs-surface">
                                        <span className="grid min-w-0 flex-1 gap-1 text-sm">
                                            <span className="flex flex-wrap items-center justify-between gap-2">
                                                <span className="font-semibold text-vs-text">{item.customer ?? 'Cliente não informado'}</span>
                                                <StatusPill status={item.status} label={item.status_label} />
                                            </span>
                                            <span className="text-vs-text">{item.service ?? 'Serviço a definir'}</span>
                                            <span className="text-xs text-vs-muted">
                                                #{item.id} · {item.created_at} · {item.origin_label}{item.priority !== 'Normal' && ` · Prioridade ${item.priority.toLowerCase()}`}
                                            </span>
                                        </span>
                                        <ChevronRight aria-hidden="true" className="size-5 shrink-0 text-vs-muted" />
                                    </Link>
                                </li>
                            ))}
                        </ul>
                        <div className="hidden overflow-x-auto md:block">
                            <table className="w-full min-w-[880px] text-left text-sm">
                                <thead className="bg-vs-surface text-vs-muted">
                                    <tr>
                                        <th className="px-4 py-3 font-medium">Nº</th>
                                        <th className="px-4 py-3 font-medium">Cliente</th>
                                        <th className="px-4 py-3 font-medium">Serviço</th>
                                        <th className="px-4 py-3 font-medium">Origem</th>
                                        <th className="px-4 py-3 font-medium">Responsável</th>
                                        <th className="px-4 py-3 font-medium">Prioridade</th>
                                        <th className="px-4 py-3 font-medium">Situação</th>
                                        <th className="px-4 py-3 font-medium">Criada em</th>
                                        <th className="px-4 py-3 font-medium"><span className="sr-only">Ações</span></th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {requests.data.map((item) => (
                                        <tr key={item.id} className="border-t border-vs-border/70">
                                            <td className="px-4 py-3 font-medium text-vs-text">#{item.id}</td>
                                            <td className="px-4 py-3 text-vs-text">{item.customer && item.customer_id ? <Link href={customerShow.url({ customer: item.customer_id })} className="hover:text-vs-link hover:underline">{item.customer}</Link> : (item.customer ?? '—')}</td>
                                            <td className="px-4 py-3 text-vs-muted">{item.service ?? 'A definir'}</td>
                                            <td className="px-4 py-3"><OriginLabel origin={item.origin} label={item.origin_label} /></td>
                                            <td className="px-4 py-3 text-vs-muted">{item.assignee ?? '—'}</td>
                                            <td className="px-4 py-3 text-vs-muted">{item.priority}</td>
                                            <td className="px-4 py-3"><StatusPill status={item.status} label={item.status_label} /></td>
                                            <td className="px-4 py-3 text-vs-muted">{item.created_at}</td>
                                            <td className="px-4 py-3 text-right">
                                                <Link href={show.url({ serviceRequest: item.id })} className="font-medium text-vs-link hover:underline">Abrir</Link>
                                            </td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                        </div>
                    </Card>
                )}

                <Pagination links={requests.links} />
            </div>
        </>
    );
}
