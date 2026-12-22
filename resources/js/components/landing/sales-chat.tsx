import { useEffect } from 'react';

export type SalesChatConfig = { widget_key: string; script_url: string };

/** Cancels the watcher left by the last visit to the landing page. */
let stopWatching: (() => void) | undefined;

function removeChat() {
    document
        .getElementById('vetorchat-widget')
        ?.dispatchEvent(new Event('vetorchat:destroy'));
}

/** VetorLeads chat, only on the landing page: it is removed when leaving, so it never shows inside the panel. */
export function SalesChat({ config }: { config: SalesChatConfig | null }) {
    const scriptUrl = config?.script_url;
    const widgetKey = config?.widget_key;

    useEffect(() => {
        if (!scriptUrl || !widgetKey) {
            return;
        }

        stopWatching?.();
        const script = document.createElement('script');
        script.src = scriptUrl;
        script.async = true;
        script.dataset.widgetKey = widgetKey;
        script.dataset.product = 'vetorsmart';
        script.dataset.zIndex = '40';
        document.body.append(script);

        return () => {
            script.remove();
            removeChat();
            // Left before the chat finished loading: remove it as soon as it appears.
            const observer = new MutationObserver(removeChat);
            observer.observe(document.body, { childList: true });
            const timer = window.setTimeout(() => observer.disconnect(), 15000);
            stopWatching = () => {
                window.clearTimeout(timer);
                observer.disconnect();
            };
        };
    }, [scriptUrl, widgetKey]);

    return null;
}
