import { useEffect, useRef } from 'react';

interface Turnstile {
    render: (element: HTMLElement, options: { sitekey: string }) => string;
    remove: (widget: string) => void;
}

const SCRIPT_ID = 'cf-turnstile-script';

/**
 * Cloudflare Turnstile inside a form, which then carries the answer as
 * cf-turnstile-response. An answer works once: give it a new key for
 * another attempt.
 */
export function Captcha({ siteKey }: { siteKey: string }) {
    const box = useRef<HTMLDivElement>(null);

    useEffect(() => {
        const turnstile = () => (window as unknown as { turnstile?: Turnstile }).turnstile;
        let widget: string | undefined;

        const show = () => {
            if (box.current && widget === undefined) {
                widget = turnstile()?.render(box.current, { sitekey: siteKey });
            }
        };

        let script = document.getElementById(SCRIPT_ID) as HTMLScriptElement | null;

        if (turnstile()) {
            show();
        } else {
            if (!script) {
                script = document.createElement('script');
                script.id = SCRIPT_ID;
                script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js';
                script.async = true;
                document.head.appendChild(script);
            }
            script.addEventListener('load', show);
        }

        return () => {
            script?.removeEventListener('load', show);
            if (widget !== undefined) turnstile()?.remove(widget);
        };
    }, [siteKey]);

    return <div ref={box} />;
}
