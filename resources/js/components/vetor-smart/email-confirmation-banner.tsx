import { useForm, usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import { send } from '@/routes/email-confirmation';

/**
 * Reminder to confirm the e-mail address. Owners get the button that sends the link; the rest of the team only learns
 * that customer e-mails are paused.
 */
export function EmailConfirmationBanner() {
    const { emailConfirmation } = usePage().props;
    const form = useForm({});

    if (!emailConfirmation) {
        return null;
    }

    const { email, paused } = emailConfirmation;

    return (
        <div
            role="status"
            className="mx-4 mt-4 flex flex-col gap-3 rounded-md border border-amber-500/60 bg-amber-50 px-4 py-3 text-sm text-amber-900 md:mx-6 md:flex-row md:items-center md:justify-between dark:bg-amber-950/40 dark:text-amber-100"
        >
            {email === null ? (
                <p>
                    Os e-mails para clientes estão pausados até o proprietário
                    da empresa confirmar o e-mail dele.
                </p>
            ) : (
                <>
                    <p>
                        <strong className="break-all">
                            Confirme seu e-mail ({email}).
                        </strong>{' '}
                        {paused
                            ? 'Enquanto isso, a empresa não envia e-mails a clientes, como confirmações e lembretes, e não é possível contratar um plano.'
                            : 'Seus clientes continuam recebendo os e-mails. A confirmação é exigida para contratar um plano.'}
                    </p>
                    <Button
                        type="button"
                        variant="outline"
                        disabled={form.processing || form.wasSuccessful}
                        onClick={() =>
                            form.post(send.url(), { preserveScroll: true })
                        }
                        className="h-11 shrink-0 border-amber-600 bg-transparent text-amber-900 hover:bg-amber-100 md:h-9 dark:text-amber-100 dark:hover:bg-amber-900/40"
                    >
                        {form.wasSuccessful
                            ? 'Link enviado'
                            : 'Enviar link de confirmação'}
                    </Button>
                </>
            )}
        </div>
    );
}
