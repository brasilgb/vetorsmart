import { StrictMode, useEffect, useSyncExternalStore } from 'react';
import { createRoot } from 'react-dom/client';
import { Button } from '@/components/ui/button';
import { Skeleton } from '@/components/ui/skeleton';
import { AppointmentScreen } from './appointment-screen';
import { DayScreen } from './day-screen';
import { useField } from './use-field';

/**
 * Field app (/campo). A small application apart from the Inertia panel because it has to open and work without a
 * connection: the page is a fixed shell, and the data lives in the browser database (see store.ts and sync.ts).
 */
const subscribe = (notify: () => void) => {
    window.addEventListener('hashchange', notify);

    return () => window.removeEventListener('hashchange', notify);
};

/** The open appointment is in the address (#12), so the back button of the phone returns to the list. */
const useOpenAppointment = (): number =>
    Number(useSyncExternalStore(subscribe, () => location.hash.slice(1)));

function Message({ text, action }: { text: string; action?: React.ReactNode }) {
    return (
        <main className="mx-auto grid min-h-dvh max-w-lg content-center gap-4 p-6 text-center">
            <p className="text-vs-muted">{text}</p>
            {action}
        </main>
    );
}

function FieldApp() {
    const field = useField();
    const openId = useOpenAppointment();
    const { day, outcome, loaded, syncing } = field;

    useEffect(() => {
        window.scrollTo(0, 0);
    }, [openId]);

    if (day === null) {
        if (!loaded || syncing || outcome === null) {
            return (
                <main
                    className="mx-auto grid max-w-lg gap-3 p-4"
                    aria-busy="true"
                    aria-label="Carregando sua agenda"
                >
                    <Skeleton className="h-20" />
                    <Skeleton className="h-28" />
                    <Skeleton className="h-28" />
                </main>
            );
        }

        if (outcome.state === 'signed-out') {
            return (
                <Message
                    text="Entre com seu e-mail e senha para ver sua agenda."
                    action={
                        <Button
                            asChild
                            className="h-14 bg-vs-blue text-white hover:bg-vs-blue-hover"
                        >
                            <a href="/login">Entrar</a>
                        </Button>
                    }
                />
            );
        }

        return (
            <Message
                text={
                    outcome.state === 'refused'
                        ? outcome.message
                        : 'Não foi possível carregar sua agenda. Conecte-se à internet na primeira vez.'
                }
                action={
                    <Button
                        type="button"
                        variant="outline"
                        className="h-14"
                        onClick={() => void field.sync()}
                    >
                        Tentar de novo
                    </Button>
                }
            />
        );
    }

    const open = day.appointments.find((item) => item.id === openId);

    return open ? (
        <AppointmentScreen
            key={open.id}
            appointment={open}
            field={field}
            onBack={() => {
                location.hash = '';
            }}
        />
    ) : (
        <DayScreen field={field} day={day} />
    );
}

const root = document.getElementById('field-app');

if (root) {
    createRoot(root).render(
        <StrictMode>
            <FieldApp />
        </StrictMode>,
    );
}

if ('serviceWorker' in navigator && import.meta.env.PROD) {
    void navigator.serviceWorker
        .register('/campo/sw', { scope: '/campo', type: 'module' })
        .catch(() => undefined);
}
