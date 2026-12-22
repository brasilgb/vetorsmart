import { Download } from 'lucide-react';
import { useEffect, useState } from 'react';
import { Button } from '@/components/ui/button';

type InstallPrompt = Event & { prompt(): Promise<unknown> };

const DISMISSED = 'campo-instalar-dispensado';

const isInstalled = () =>
    window.matchMedia('(display-mode: standalone)').matches ||
    ('standalone' in navigator && navigator.standalone === true);

const isIphone = () => /iphone|ipad|ipod/i.test(navigator.userAgent);

/** Invitation to put the app on the home screen: a button where the browser allows it, the steps on the iPhone. */
export function InstallCard() {
    const [prompt, setPrompt] = useState<InstallPrompt | null>(null);
    const [hidden, setHidden] = useState(
        () => isInstalled() || localStorage.getItem(DISMISSED) === '1',
    );

    useEffect(() => {
        const keep = (event: Event) => {
            event.preventDefault();
            setPrompt(event as InstallPrompt);
        };
        const hide = () => setHidden(true);

        window.addEventListener('beforeinstallprompt', keep);
        window.addEventListener('appinstalled', hide);

        return () => {
            window.removeEventListener('beforeinstallprompt', keep);
            window.removeEventListener('appinstalled', hide);
        };
    }, []);

    if (hidden || (prompt === null && !isIphone())) {
        return null;
    }

    const dismiss = () => {
        localStorage.setItem(DISMISSED, '1');
        setHidden(true);
    };

    return (
        <section className="grid gap-3 rounded-xl border border-vs-border bg-white p-4">
            <div className="flex gap-3">
                <Download
                    className="mt-0.5 size-5 shrink-0 text-vs-blue"
                    aria-hidden
                />
                <div>
                    <h2 className="font-semibold">Instale no celular</h2>
                    <p className="text-sm text-vs-muted">
                        {prompt
                            ? 'Abra pelo ícone na tela inicial, mesmo sem internet.'
                            : 'No Safari, toque em Compartilhar e depois em Adicionar à Tela de Início.'}
                    </p>
                </div>
            </div>
            <div className="flex gap-2">
                {prompt && (
                    <Button
                        type="button"
                        className="h-11 flex-1 bg-vs-blue text-white hover:bg-vs-blue-hover"
                        onClick={() => void prompt.prompt()}
                    >
                        Instalar
                    </Button>
                )}
                <Button
                    type="button"
                    variant="ghost"
                    className="h-11"
                    onClick={dismiss}
                >
                    Agora não
                </Button>
            </div>
        </section>
    );
}
