import { Link, router } from '@inertiajs/react';
import { useState } from 'react';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { ConfirmAction } from '@/components/vetor-smart/confirm-action';
import { approve, cancel, create, edit, reject, revise, send } from '@/routes/tenant/quotes';

export type QuoteRow = {
    id: number;
    number: number;
    status: { key: 'draft' | 'sent' | 'approved' | 'rejected' | 'cancelled' | 'expired'; label: string };
    total: string;
    valid_until: string;
    sent_at: string | null;
    decided_at: string | null;
    decision_reason: string | null;
    customer_link: string | null;
    whatsapp_url: string | null;
    can_edit: boolean;
    can_send: boolean;
    can_record_answer: boolean;
    can_cancel: boolean;
    can_revise: boolean;
};

const tones: Record<QuoteRow['status']['key'], string> = {
    draft: 'bg-vs-tint-slate text-vs-ink-slate',
    sent: 'bg-vs-tint-blue text-vs-ink-blue',
    approved: 'bg-vs-tint-green text-vs-ink-green',
    rejected: 'bg-vs-tint-orange text-vs-ink-orange',
    cancelled: 'bg-vs-tint-slate text-vs-ink-slate',
    expired: 'bg-vs-tint-orange text-vs-ink-orange',
};

/**
 * Quotes of a service request: the current one first, with the action that moves it forward in evidence (send a draft,
 * follow up a sent one on WhatsApp), and the history below.
 */
export function QuotesCard({ requestId, quotes, canCreate }: { requestId: number; quotes: QuoteRow[]; canCreate: boolean }) {
    const [busy, setBusy] = useState(false);
    const post = (url: string, data: Record<string, string> = {}) => {
        router.post(url, data, { preserveScroll: true, onStart: () => setBusy(true), onFinish: () => setBusy(false) });
    };

    return (
        <Card className="grid gap-3 border-vs-border/70 p-5 shadow-sm">
            <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-base font-semibold text-vs-text">Propostas</h2>
                {canCreate && (
                    <Button asChild size="sm" className="bg-vs-blue text-white hover:bg-vs-blue-hover">
                        <Link href={create.url({ serviceRequest: requestId })}>Nova proposta</Link>
                    </Button>
                )}
            </div>

            {quotes.length === 0 ? (
                <p className="text-sm text-vs-muted">
                    Nenhuma proposta ainda. Monte uma proposta com os itens e valores e envie ao cliente para aprovação por link, sem precisar de login.
                </p>
            ) : (
                <ul className="grid gap-3">
                    {quotes.map((quote) => (
                        <li key={quote.id} className="grid gap-2 rounded-md border border-vs-border/70 p-3 text-sm">
                            <div className="flex flex-wrap items-center justify-between gap-2">
                                <p className="font-semibold text-vs-text">
                                    Nº {quote.number} · {quote.total}
                                </p>
                                <span className={`inline-flex w-fit items-center rounded-full px-2 py-0.5 text-xs font-medium ${tones[quote.status.key]}`}>{quote.status.label}</span>
                            </div>
                            <p className="text-vs-muted">
                                Válida até {quote.valid_until}
                                {quote.sent_at && ` · enviada em ${quote.sent_at}`}
                                {quote.decided_at && ` · respondida em ${quote.decided_at}`}
                            </p>
                            {quote.decision_reason && <p className="text-vs-muted">Motivo: {quote.decision_reason}</p>}

                            <div className="flex flex-wrap gap-2">
                                {quote.can_edit && (
                                    <Button asChild size="sm" variant="outline">
                                        <Link href={edit.url({ quote: quote.id })}>Editar</Link>
                                    </Button>
                                )}
                                {quote.can_send && (
                                    <ConfirmAction
                                        trigger={<Button type="button" size="sm" className="bg-vs-blue text-white hover:bg-vs-blue-hover" disabled={busy}>Enviar ao cliente</Button>}
                                        title={`Enviar a proposta nº ${quote.number}?`}
                                        description="Os itens ficam congelados. O cliente recebe o link por e-mail, se tiver e-mail cadastrado, e você também pode mandar pelo WhatsApp. Outra proposta desta solicitação ainda sem resposta é substituída."
                                        confirmLabel="Enviar"
                                        onConfirm={() => post(send.url({ quote: quote.id }))}
                                    />
                                )}
                                {quote.whatsapp_url && (
                                    <Button asChild size="sm" variant="outline">
                                        <a href={quote.whatsapp_url} target="_blank" rel="noopener noreferrer">Enviar no WhatsApp</a>
                                    </Button>
                                )}
                                {quote.customer_link && (
                                    <Button asChild size="sm" variant="ghost">
                                        <a href={quote.customer_link} target="_blank" rel="noopener noreferrer">Ver como o cliente</a>
                                    </Button>
                                )}
                                {quote.can_record_answer && (
                                    <>
                                        <ConfirmAction
                                            trigger={<Button type="button" size="sm" variant="outline" disabled={busy}>Cliente aprovou</Button>}
                                            title="Registrar a aprovação do cliente?"
                                            description="Use quando o cliente aprovou por telefone ou mensagem. Fica registrado em seu nome no histórico."
                                            confirmLabel="Registrar aprovação"
                                            onConfirm={() => post(approve.url({ quote: quote.id }))}
                                        />
                                        <ConfirmAction
                                            trigger={<Button type="button" size="sm" variant="outline" disabled={busy}>Cliente recusou</Button>}
                                            title="Registrar a recusa do cliente?"
                                            description="Use quando o cliente recusou por telefone ou mensagem. Você pode criar uma nova versão depois."
                                            confirmLabel="Registrar recusa"
                                            destructive
                                            onConfirm={() => post(reject.url({ quote: quote.id }))}
                                        />
                                    </>
                                )}
                                {quote.can_revise && (
                                    <Button type="button" size="sm" variant="ghost" disabled={busy} onClick={() => post(revise.url({ quote: quote.id }))}>
                                        Nova versão
                                    </Button>
                                )}
                                {quote.can_cancel && (
                                    <ConfirmAction
                                        trigger={<Button type="button" size="sm" variant="ghost" className="text-vs-danger" disabled={busy}>Cancelar</Button>}
                                        title={`Cancelar a proposta nº ${quote.number}?`}
                                        description="O link enviado ao cliente deixa de aceitar resposta."
                                        confirmLabel="Cancelar proposta"
                                        destructive
                                        onConfirm={() => post(cancel.url({ quote: quote.id }))}
                                    />
                                )}
                            </div>
                        </li>
                    ))}
                </ul>
            )}
        </Card>
    );
}
