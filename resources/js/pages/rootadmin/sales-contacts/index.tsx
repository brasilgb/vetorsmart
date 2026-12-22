import { Head } from '@inertiajs/react';
import { Card } from '@/components/ui/card';
import { Pagination } from '@/components/vetor-smart/pagination';
import type { Paginator } from '@/types';

type Contact = {
    id: number;
    name: string;
    email: string;
    phone: string | null;
    company_name: string | null;
    message: string;
    created_at: string | null;
    crm_sent_at: string | null;
    crm_error: string | null;
};

function Delivery({ contact }: { contact: Contact }) {
    if (contact.crm_sent_at) {
        return (
            <p className="text-xs text-vs-muted">
                Enviado ao VetorLeads em {contact.crm_sent_at}
            </p>
        );
    }

    return contact.crm_error ? (
        <p className="text-xs text-destructive">
            Não chegou ao VetorLeads: {contact.crm_error}
        </p>
    ) : (
        <p className="text-xs text-vs-muted">Ainda não enviado ao VetorLeads</p>
    );
}

/** Contacts of the landing page, newest first. They are answered in VetorLeads; here they are only kept and traced. */
export default function SalesContactsIndex({
    contacts,
}: {
    contacts: Paginator<Contact>;
}) {
    return (
        <>
            <Head title="Contatos comerciais" />

            <div className="flex flex-1 flex-col gap-6 p-4 md:p-6">
                <div>
                    <h1 className="text-2xl font-semibold text-vs-text">
                        Contatos comerciais
                    </h1>
                    <p className="text-sm text-vs-muted">
                        Mensagens enviadas pela página de vendas. O atendimento
                        é feito no VetorLeads.
                    </p>
                </div>

                <Card className="overflow-hidden border-vs-border/70 py-0 shadow-sm">
                    {contacts.data.length === 0 ? (
                        <p className="px-4 py-8 text-center text-sm text-vs-muted">
                            Nenhum contato recebido.
                        </p>
                    ) : (
                        <ul className="divide-y divide-vs-border/70">
                            {contacts.data.map((contact) => (
                                <li key={contact.id} className="space-y-2 p-4">
                                    <div>
                                        <p className="font-medium text-vs-text">
                                            {contact.name}
                                        </p>
                                        <p className="text-sm break-words text-vs-muted">
                                            <a
                                                href={`mailto:${contact.email}`}
                                                className="underline"
                                            >
                                                {contact.email}
                                            </a>
                                            {[
                                                contact.phone,
                                                contact.company_name,
                                                contact.created_at,
                                            ]
                                                .filter(Boolean)
                                                .map((value) => ` · ${value}`)
                                                .join('')}
                                        </p>
                                    </div>
                                    <p className="text-sm break-words whitespace-pre-line text-vs-text">
                                        {contact.message}
                                    </p>
                                    <Delivery contact={contact} />
                                </li>
                            ))}
                        </ul>
                    )}
                </Card>

                <Pagination links={contacts.links} />
            </div>
        </>
    );
}
