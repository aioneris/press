import { cn } from '@/lib/utils';
import { router } from '@inertiajs/react';
import { useCallback, useEffect, useState } from 'react';
import { FOCUS_RING, SmartLink } from './links';

/**
 * Outside analytics, configured in Site Settings › Website › Analytics and
 * privacy. The server shares checked identifiers only (App\Services\
 * Analytics\AnalyticsIntegrations); each provider's script is built here
 * from a fixed template, so no pasted code ever runs.
 */
export interface AnalyticsConfig {
    provider: 'google' | 'plausible' | 'umami' | 'matomo';
    settings: Record<string, string>;
    consent_required: boolean;
    banner_text: string | null;
    policy_url: string | null;
    cookie_url: string | null;
}

const STORAGE_KEY = 'cp-consent';
const OPEN_EVENT = 'cp:privacy-choices';

/** Cookies the supported providers set, removed when a visitor withdraws consent. */
const PROVIDER_COOKIES = /^(_ga|_gid|_gat|_pk_|mtm_|matomo_|_pk_id|_pk_ses)/;

type Choice = 'granted' | 'denied' | null;

/** Visitors are asked again after six months. */
const CHOICE_DAYS = 182;

/**
 * The browser says not to track: Global Privacy Control or Do Not Track.
 * Counts as a no until the visitor says yes here themselves.
 */
function browserSaysNo(): boolean {
    const browser = window.navigator as Navigator & { globalPrivacyControl?: boolean };

    return browser.globalPrivacyControl === true || browser.doNotTrack === '1';
}

function readChoice(): Choice {
    try {
        const stored = JSON.parse(window.localStorage.getItem(STORAGE_KEY) ?? 'null');

        const age = Date.now() - Date.parse(stored?.at ?? '');

        if (!(age < CHOICE_DAYS * 86_400_000)) {
            return null;
        }

        return stored?.analytics === true ? 'granted' : stored?.analytics === false ? 'denied' : null;
    } catch {
        return null;
    }
}

function saveChoice(granted: boolean) {
    try {
        window.localStorage.setItem(STORAGE_KEY, JSON.stringify({ analytics: granted, at: new Date().toISOString(), version: 1 }));
    } catch {
        // Storage blocked: the choice lasts for this page view only.
    }
}

function clearProviderCookies() {
    const host = window.location.hostname;
    const domains = ['', host, `.${host}`, `.${host.split('.').slice(-2).join('.')}`];

    document.cookie.split(';').forEach((cookie) => {
        const name = cookie.split('=')[0].trim();

        if (PROVIDER_COOKIES.test(name)) {
            domains.forEach((domain) => {
                document.cookie = `${name}=; Max-Age=0; path=/${domain ? `; domain=${domain}` : ''}`;
            });
        }
    });
}

function addScript(src: string, attributes: Record<string, string> = {}) {
    if (document.querySelector(`script[data-cp-analytics][src="${src}"]`)) {
        return;
    }

    const script = document.createElement('script');
    script.src = src;
    script.async = true;
    script.defer = true;
    script.dataset.cpAnalytics = '';
    Object.entries(attributes).forEach(([key, value]) => script.setAttribute(key, value));
    document.head.appendChild(script);
}

type AnalyticsWindow = Window & { dataLayer?: unknown[]; gtag?: (...args: unknown[]) => void; _paq?: unknown[][] };

/** Load the provider once. Returns a function that records an Inertia page change, if the provider needs one. */
function load(config: AnalyticsConfig): (() => void) | null {
    const w = window as AnalyticsWindow;
    const { settings } = config;

    switch (config.provider) {
        case 'google':
            w.dataLayer = w.dataLayer ?? [];
            w.gtag =
                w.gtag ??
                function gtag() {
                    // eslint-disable-next-line prefer-rest-params
                    w.dataLayer!.push(arguments);
                };
            w.gtag('js', new Date());
            w.gtag('config', settings.measurement_id);
            addScript(`https://www.googletagmanager.com/gtag/js?id=${encodeURIComponent(settings.measurement_id)}`);
            // GA4 counts history changes itself.
            return null;
        case 'plausible':
            addScript(`https://${settings.host}/js/script.js`, { 'data-domain': settings.domain });
            return null;
        case 'umami':
            addScript(`https://${settings.host}/script.js`, { 'data-website-id': settings.website_id });
            return null;
        case 'matomo':
            w._paq = w._paq ?? [];
            w._paq.push(['setTrackerUrl', `${settings.url}matomo.php`], ['setSiteId', settings.site_id], ['trackPageView'], ['enableLinkTracking']);
            addScript(`${settings.url}matomo.js`);

            return () => w._paq!.push(['setCustomUrl', window.location.href], ['setDocumentTitle', document.title], ['trackPageView']);
    }
}

/** A button for the footer that reopens the consent banner. */
export function PrivacyChoicesButton({ className }: { className?: string }) {
    return (
        <button type="button" onClick={() => window.dispatchEvent(new Event(OPEN_EVENT))} className={className}>
            Privacy choices
        </button>
    );
}

/**
 * Loads the configured analytics, after consent when the site asks for it,
 * and shows the banner where visitors give or withdraw that consent.
 */
export function Analytics({ config, disabled }: { config: AnalyticsConfig | null | undefined; disabled: boolean }) {
    const [choice, setChoice] = useState<Choice>(null);
    const [open, setOpen] = useState(false);
    const [ready, setReady] = useState(false);

    // Read the stored choice after loading, so server and browser render alike.
    useEffect(() => {
        setChoice(readChoice());
        setReady(true);
    }, []);

    useEffect(() => {
        const show = () => setOpen(true);
        window.addEventListener(OPEN_EVENT, show);

        return () => window.removeEventListener(OPEN_EVENT, show);
    }, []);

    // Sites that do not ask still respect a browser set to refuse tracking.
    const allowed = !!config && !disabled && ready && (choice === 'granted' || (!config.consent_required && !browserSaysNo()));

    useEffect(() => {
        if (!allowed || !config) {
            return;
        }

        const track = load(config);

        // The current page is counted as the script loads; this counts later Inertia visits.
        return track ? router.on('navigate', track) : undefined;
    }, [allowed, config]);

    const decide = useCallback(
        (granted: boolean) => {
            const withdrawn = choice === 'granted' && !granted;
            saveChoice(granted);
            setChoice(granted ? 'granted' : 'denied');
            setOpen(false);

            // A loaded script cannot be unloaded: clear its cookies and start afresh without it.
            if (withdrawn) {
                clearProviderCookies();
                window.location.reload();
            }
        },
        [choice],
    );

    if (!config || disabled || !config.consent_required || !ready || (!open && (choice !== null || browserSaysNo()))) {
        return null;
    }

    // Saying no is as easy as saying yes: both buttons look the same.
    const button = cn(
        'rounded-site-button bg-site-primary text-site-primary-contrast min-h-11 px-5 text-sm font-semibold transition hover:opacity-90',
        FOCUS_RING,
    );

    return (
        <section
            aria-label="Privacy choices"
            className="bg-site-surface border-site-border text-site-text fixed inset-x-3 bottom-3 z-50 mx-auto max-w-2xl rounded-2xl border p-5 shadow-xl sm:inset-x-6"
        >
            <p className="text-sm leading-relaxed">
                {config.banner_text || 'We would like to use analytics to see how our website is used. Is that OK?'}
                {(config.policy_url || config.cookie_url) && ' '}
                {config.policy_url && (
                    <SmartLink href={config.policy_url} className={cn('text-site-primary rounded-sm underline', FOCUS_RING)}>
                        Privacy policy
                    </SmartLink>
                )}
                {config.policy_url && config.cookie_url && ' · '}
                {config.cookie_url && (
                    <SmartLink href={config.cookie_url} className={cn('text-site-primary rounded-sm underline', FOCUS_RING)}>
                        Cookie policy
                    </SmartLink>
                )}
            </p>
            <div className="mt-4 flex flex-wrap gap-3">
                <button type="button" onClick={() => decide(false)} className={button}>
                    Reject analytics
                </button>
                <button type="button" onClick={() => decide(true)} className={button}>
                    Accept analytics
                </button>
                {choice !== null && (
                    <p className="text-site-text-muted self-center text-xs">Currently: {choice === 'granted' ? 'accepted' : 'declined'}</p>
                )}
            </div>
        </section>
    );
}
