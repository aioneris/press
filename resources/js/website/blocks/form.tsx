import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import type { PublicFormField } from '@/types/website';
import { useForm, usePage } from '@inertiajs/react';
import { CheckCircle2, LoaderCircle } from 'lucide-react';
import { useEffect, useRef, type FormEvent } from 'react';
import { BlockHeading, BlockShell } from '../block-shell';
import { focusFirstError } from '../focus-first-error';
import { FOCUS_RING } from '../links';
import type { BlockProps } from './types';

const INPUT = cn(
    'border-site-field bg-site-background text-site-text placeholder:text-site-text-muted rounded-site block w-full border px-3.5 py-2.5 text-base',
    FOCUS_RING,
);

type Answers = Record<string, string | boolean>;

function initialAnswers(fields: PublicFormField[]): Answers {
    return Object.fromEntries(fields.map((field) => [field.key, field.type === 'checkbox' || field.type === 'consent' ? false : '']));
}

/** Loads Cloudflare Turnstile once, only on pages with a form that uses it. */
function useTurnstile(siteKey: string | null) {
    useEffect(() => {
        if (!siteKey || document.getElementById('cf-turnstile-script')) return;
        const script = document.createElement('script');
        script.id = 'cf-turnstile-script';
        script.src = 'https://challenges.cloudflare.com/turnstile/v0/api.js';
        script.async = true;
        script.defer = true;
        document.head.appendChild(script);
    }, [siteKey]);
}

/** The star is for the eye: the field itself tells screen readers it is required. */
function Required() {
    return (
        <span className="text-site-error" aria-hidden="true">
            {' '}
            *
        </span>
    );
}

export default function FormBlock({ block, nested }: BlockProps<'form'>) {
    const { heading, intro, form } = block.data;
    const { formSubmitted } = usePage<SharedData>().props;
    const ref = useRef<HTMLFormElement>(null);
    // website_url is the honeypot (App\Services\Forms\FormSubmitter::HONEYPOT).
    const { data, setData, post, processing, errors, transform, reset } = useForm<{
        fields: Answers;
        token: string;
        page: string;
        captcha: string;
        website_url: string;
    }>({ fields: initialAnswers(form.fields), token: form.token, page: '', captcha: '', website_url: '' });

    useTurnstile(form.captcha_site_key);

    const sent = formSubmitted?.form === form.id ? formSubmitted.message : null;

    // The form makes way for the message: take the keyboard and screen readers along.
    const thanks = useRef<HTMLDivElement>(null);
    useEffect(() => {
        if (sent) thanks.current?.focus();
    }, [sent]);

    const error = (key: string) => (errors as Record<string, string | undefined>)[`fields.${key}`];

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const captcha = ref.current ? String(new FormData(ref.current).get('cf-turnstile-response') ?? '') : '';
        transform((current) => ({ ...current, page: window.location.pathname, captcha }));
        post(form.action, { preserveScroll: true, onSuccess: () => reset('fields'), onError: () => focusFirstError(ref.current) });
    };

    const setAnswer = (key: string, value: string | boolean) => setData('fields', { ...data.fields, [key]: value });

    return (
        <BlockShell settings={block.settings} nested={nested} defaultWidth="narrow">
            {heading && <BlockHeading className="mb-3">{heading}</BlockHeading>}
            {intro && <p className="text-site-text-muted mb-8 text-lg">{intro}</p>}

            {sent ? (
                <div
                    ref={thanks}
                    tabIndex={-1}
                    role="status"
                    className="border-site-border bg-site-surface rounded-site flex items-start gap-3 border p-5 text-left outline-none"
                >
                    <CheckCircle2 className="text-site-success mt-0.5 size-5 shrink-0" aria-hidden="true" />
                    <p className="font-medium">{sent}</p>
                </div>
            ) : (
                <form ref={ref} onSubmit={submit} noValidate className="space-y-5 text-left">
                    {form.fields.map((field) => {
                        const id = `form-${form.id}-${field.key}`;
                        const message = error(field.key);
                        const describedBy = [field.help ? `${id}-help` : null, message ? `${id}-error` : null].filter(Boolean).join(' ') || undefined;
                        const common = {
                            id,
                            name: field.key,
                            required: field.required,
                            'aria-invalid': message ? true : undefined,
                            'aria-describedby': describedBy,
                        };

                        if (field.type === 'checkbox' || field.type === 'consent') {
                            return (
                                <div key={field.key}>
                                    <label htmlFor={id} className="flex items-start gap-3">
                                        <input
                                            {...common}
                                            type="checkbox"
                                            checked={data.fields[field.key] === true}
                                            onChange={(e) => setAnswer(field.key, e.target.checked)}
                                            className={cn('accent-site-primary mt-1 size-4 shrink-0', FOCUS_RING)}
                                        />
                                        <span>
                                            {field.label}
                                            {field.required && field.type === 'checkbox' && <Required />}
                                        </span>
                                    </label>
                                    {field.help && (
                                        <p id={`${id}-help`} className="text-site-text-muted mt-1 ml-7 text-sm">
                                            {field.help}
                                        </p>
                                    )}
                                    {message && (
                                        <p id={`${id}-error`} className="text-site-error mt-1 ml-7 text-sm">
                                            {message}
                                        </p>
                                    )}
                                </div>
                            );
                        }

                        const value = String(data.fields[field.key] ?? '');

                        return (
                            <div key={field.key}>
                                <label htmlFor={id} className="mb-1.5 block text-sm font-semibold">
                                    {field.label}
                                    {field.required && <Required />}
                                </label>
                                {field.type === 'textarea' ? (
                                    <textarea
                                        {...common}
                                        rows={5}
                                        value={value}
                                        maxLength={field.max_length ?? undefined}
                                        placeholder={field.placeholder ?? undefined}
                                        onChange={(e) => setAnswer(field.key, e.target.value)}
                                        className={INPUT}
                                    />
                                ) : field.type === 'select' ? (
                                    <select {...common} value={value} onChange={(e) => setAnswer(field.key, e.target.value)} className={INPUT}>
                                        <option value="">{field.placeholder ?? 'Choose…'}</option>
                                        {field.options.map((option) => (
                                            <option key={option} value={option}>
                                                {option}
                                            </option>
                                        ))}
                                    </select>
                                ) : (
                                    <input
                                        {...common}
                                        type={field.type}
                                        value={value}
                                        maxLength={field.max_length ?? undefined}
                                        placeholder={field.placeholder ?? undefined}
                                        autoComplete={field.type === 'email' ? 'email' : field.type === 'tel' ? 'tel' : undefined}
                                        onChange={(e) => setAnswer(field.key, e.target.value)}
                                        className={INPUT}
                                    />
                                )}
                                {field.help && (
                                    <p id={`${id}-help`} className="text-site-text-muted mt-1 text-sm">
                                        {field.help}
                                    </p>
                                )}
                                {message && (
                                    <p id={`${id}-error`} className="text-site-error mt-1 text-sm">
                                        {message}
                                    </p>
                                )}
                            </div>
                        );
                    })}

                    {/* Left empty by people; bots that fill every field are ignored. */}
                    <div aria-hidden="true" className="absolute -left-[9999px] h-px w-px overflow-hidden">
                        <label htmlFor={`form-${form.id}-hp`}>Leave this empty</label>
                        <input
                            id={`form-${form.id}-hp`}
                            type="text"
                            tabIndex={-1}
                            autoComplete="off"
                            value={data.website_url}
                            onChange={(e) => setData('website_url', e.target.value)}
                        />
                    </div>

                    {form.captcha_site_key && <div className="cf-turnstile" data-sitekey={form.captcha_site_key} />}

                    {(errors as Record<string, string | undefined>).captcha && (
                        <p role="alert" className="text-site-error text-sm">
                            {(errors as Record<string, string | undefined>).captcha}
                        </p>
                    )}
                    {(errors as Record<string, string | undefined>).fields && (
                        <p role="alert" className="text-site-error text-sm">
                            {(errors as Record<string, string | undefined>).fields}
                        </p>
                    )}

                    <button
                        type="submit"
                        disabled={processing}
                        className={cn(
                            'bg-site-primary text-site-primary-contrast inline-flex items-center gap-2 rounded-[var(--site-button-radius)] px-5 py-3 text-sm font-semibold shadow-sm transition hover:opacity-90 disabled:opacity-60',
                            FOCUS_RING,
                        )}
                    >
                        {processing && <LoaderCircle className="size-4 animate-spin" aria-hidden="true" />}
                        {form.submit_label}
                    </button>
                </form>
            )}
        </BlockShell>
    );
}
