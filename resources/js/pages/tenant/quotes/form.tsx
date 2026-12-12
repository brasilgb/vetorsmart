import { Head, Link, useForm } from '@inertiajs/react';
import { Plus, Trash2 } from 'lucide-react';
import { Button } from '@/components/ui/button';
import { Card } from '@/components/ui/card';
import { Input } from '@/components/ui/input';
import { Field, selectClass } from '@/components/vetor-smart/field';
import { PageHeader } from '@/components/vetor-smart/page-header';
import { store, update } from '@/routes/tenant/quotes';
import { show as requestShow } from '@/routes/tenant/requests';

type Item = { service_id: string; description: string; quantity: string; unit_price: string };

type Props = {
    request: { id: number; customer: string | null; description: string };
    quote: { id: number; number: number } | null;
    form: { items: Item[]; discount: string; valid_until: string; notes: string };
    services: { id: number; name: string; price: string | null }[];
};

/**
 * Cents of an amount typed in reais ("1.250,50", "1250,5", "1250"), mirroring App\Support\Money::parse. Only for the
 * preview of the totals: the server computes the real ones.
 */
function cents(value: string): number {
    const clean = value.replace(/[R$\s ]/g, '');

    if (clean === '') {
        return 0;
    }

    const [integer, fraction = ''] = clean.includes(',') ? clean.replace(/\./g, '').split(',') : /^\d+\.\d{1,2}$/.test(clean) ? clean.split('.') : [clean.replace(/\./g, ''), ''];

    if (!/^\d{1,10}$/.test(integer) || !/^\d{0,2}$/.test(fraction)) {
        return 0;
    }

    return Number(integer) * 100 + Number(fraction.padEnd(2, '0'));
}

const brl = (value: number) => (value / 100).toLocaleString('pt-BR', { style: 'currency', currency: 'BRL' });

const emptyItem: Item = { service_id: '', description: '', quantity: '1', unit_price: '' };

export default function QuoteForm({ request, quote, form: initial, services }: Props) {
    const form = useForm(initial);
    const items = form.data.items;

    const lineTotal = (item: Item) => Math.round((cents(item.quantity.replace('.', ',')) * cents(item.unit_price)) / 100);
    const subtotal = items.reduce((sum, item) => sum + lineTotal(item), 0);
    const discount = cents(form.data.discount);
    const total = Math.max(subtotal - discount, 0);

    const setItem = (index: number, changes: Partial<Item>) => {
        form.setData('items', items.map((item, position) => (position === index ? { ...item, ...changes } : item)));
    };

    const chooseService = (index: number, serviceId: string) => {
        const service = services.find((candidate) => String(candidate.id) === serviceId);
        const current = items[index];

        setItem(index, {
            service_id: serviceId,
            description: service && (current.description === '' || services.some((candidate) => candidate.name === current.description)) ? service.name : current.description,
            unit_price: service?.price && current.unit_price === '' ? service.price : current.unit_price,
        });
    };

    const submit = (event: React.FormEvent) => {
        event.preventDefault();

        if (quote) {
            form.patch(update.url({ quote: quote.id }));
        } else {
            form.post(store.url({ serviceRequest: request.id }));
        }
    };

    const itemError = (index: number, field: keyof Item) => (form.errors as Record<string, string | undefined>)[`items.${index}.${field}`];
    const title = quote ? `Editar proposta nº ${quote.number}` : 'Nova proposta';

    return (
        <>
            <Head title={title} />

            <div className="flex flex-1 flex-col gap-6 p-4 pb-28 md:p-6">
                <PageHeader title={title} description={`Solicitação #${request.id}${request.customer ? ` · ${request.customer}` : ''}. A proposta fica em rascunho até você enviar ao cliente.`} />

                <form onSubmit={submit} className="grid gap-6">
                    <Card className="grid gap-4 border-vs-border/70 p-5 shadow-sm">
                        <div className="flex flex-wrap items-center justify-between gap-2">
                            <h2 className="text-base font-semibold text-vs-text">Itens</h2>
                            <p className="text-xs text-vs-muted">Pedido do cliente: {request.description}</p>
                        </div>
                        {(form.errors as Record<string, string | undefined>).items && (
                            <p role="alert" className="rounded-md border border-vs-danger/30 bg-vs-danger-soft px-3 py-2 text-sm text-vs-danger">
                                {(form.errors as Record<string, string | undefined>).items}
                            </p>
                        )}

                        <ol className="grid gap-4">
                            {items.map((item, index) => (
                                <li key={index} className="grid gap-3 rounded-md border border-vs-border/70 p-4 md:grid-cols-12 md:items-start">
                                    <div className="md:col-span-4">
                                        <Field id={`item-${index}-service`} label="Serviço do catálogo" hint="Opcional. Preenche descrição e valor.">
                                            <select id={`item-${index}-service`} value={item.service_id} onChange={(e) => chooseService(index, e.target.value)} className={selectClass}>
                                                <option value="">Item livre</option>
                                                {services.map((service) => (
                                                    <option key={service.id} value={service.id}>{service.name}</option>
                                                ))}
                                            </select>
                                        </Field>
                                    </div>
                                    <div className="md:col-span-8">
                                        <Field id={`item-${index}-description`} label="Descrição" error={itemError(index, 'description')}>
                                            <Input id={`item-${index}-description`} value={item.description} onChange={(e) => setItem(index, { description: e.target.value })} required maxLength={255} className="h-10" />
                                        </Field>
                                    </div>
                                    <div className="md:col-span-3">
                                        <Field id={`item-${index}-quantity`} label="Quantidade" error={itemError(index, 'quantity')}>
                                            <Input id={`item-${index}-quantity`} inputMode="decimal" value={item.quantity} onChange={(e) => setItem(index, { quantity: e.target.value })} required className="h-10" />
                                        </Field>
                                    </div>
                                    <div className="md:col-span-4">
                                        <Field id={`item-${index}-price`} label="Valor unitário (R$)" error={itemError(index, 'unit_price')}>
                                            <Input id={`item-${index}-price`} inputMode="decimal" placeholder="0,00" value={item.unit_price} onChange={(e) => setItem(index, { unit_price: e.target.value })} required className="h-10" />
                                        </Field>
                                    </div>
                                    <div className="flex items-end justify-between gap-3 md:col-span-5 md:h-full md:pt-6">
                                        <p className="text-sm text-vs-muted">
                                            Total do item: <span className="font-semibold text-vs-text">{brl(lineTotal(item))}</span>
                                        </p>
                                        {items.length > 1 && (
                                            <Button type="button" variant="ghost" size="sm" className="text-vs-danger" onClick={() => form.setData('items', items.filter((_, position) => position !== index))} aria-label={`Remover item ${index + 1}`}>
                                                <Trash2 className="size-4" aria-hidden /> Remover
                                            </Button>
                                        )}
                                    </div>
                                </li>
                            ))}
                        </ol>

                        <Button type="button" variant="outline" className="h-10 w-fit" onClick={() => form.setData('items', [...items, emptyItem])} disabled={items.length >= 50}>
                            <Plus className="size-4" aria-hidden /> Adicionar item
                        </Button>
                    </Card>

                    <Card className="grid gap-5 border-vs-border/70 p-5 shadow-sm md:grid-cols-2">
                        <Field id="discount" label="Desconto (R$)" error={form.errors.discount} hint="Opcional. Não pode passar da soma dos itens.">
                            <Input id="discount" inputMode="decimal" placeholder="0,00" value={form.data.discount} onChange={(e) => form.setData('discount', e.target.value)} className="h-10" />
                        </Field>
                        <Field id="valid_until" label="Válida até" error={form.errors.valid_until} hint="Depois desta data o cliente não consegue mais aprovar.">
                            <Input id="valid_until" type="date" value={form.data.valid_until} onChange={(e) => form.setData('valid_until', e.target.value)} required className="h-10" />
                        </Field>
                        <div className="md:col-span-2">
                            <Field id="notes" label="Condições" error={form.errors.notes} hint="Prazo de execução, garantia, forma de pagamento, o que não está incluso. O cliente vê este texto na proposta.">
                                <textarea id="notes" rows={5} maxLength={3000} value={form.data.notes} onChange={(e) => form.setData('notes', e.target.value)} className="w-full rounded-md border border-input bg-card p-3 text-sm text-vs-text focus-visible:ring-[3px] focus-visible:ring-vs-blue/30 focus-visible:outline-none" />
                            </Field>
                        </div>
                    </Card>

                    {/* Totals and actions stay within thumb reach on mobile. */}
                    <div className="fixed inset-x-0 bottom-0 z-10 border-t border-vs-border bg-vs-surface/95 p-4 backdrop-blur md:static md:rounded-md md:border md:bg-vs-surface">
                        <div className="mx-auto flex max-w-5xl flex-wrap items-center justify-between gap-3">
                            <div className="text-sm text-vs-muted" aria-live="polite">
                                {discount > 0 && <span>Subtotal {brl(subtotal)} · desconto {brl(discount)} · </span>}
                                <span className="text-base font-semibold text-vs-text">Total {brl(total)}</span>
                            </div>
                            <div className="flex gap-2">
                                <Button asChild variant="outline" className="h-11">
                                    <Link href={requestShow.url({ serviceRequest: request.id })}>Voltar</Link>
                                </Button>
                                <Button type="submit" disabled={form.processing} className="h-11 bg-vs-blue text-white hover:bg-vs-blue-hover">
                                    Salvar rascunho
                                </Button>
                            </div>
                        </div>
                    </div>
                </form>
            </div>
        </>
    );
}
