import { cn } from '@/lib/utils';
import type { AppForm as AppFormData, AppFormField, PublicLink } from '@/types/website';
import { useForm } from '@inertiajs/react';
import { CheckCircle2, LoaderCircle } from 'lucide-react';
import { useId, useRef, useState, type FormEvent, type ReactNode } from 'react';
import { Captcha } from './captcha';
import { FOCUS_RING, SmartLink } from './links';

export const INPUT = cn(
    'border-site-border bg-site-background text-site-text placeholder:text-site-text-muted rounded-site block w-full min-w-0 border px-3.5 py-2.5 text-base',
    FOCUS_RING,
);

export const PRIMARY_BUTTON = cn(
    'bg-site-primary text-site-primary-contrast inline-flex min-h-11 items-center justify-center gap-2 rounded-[var(--site-button-radius)] px-5 text-sm font-semibold shadow-sm transition hover:opacity-90 disabled:opacity-60',
    FOCUS_RING,
);

export const PLAIN_BUTTON = cn(
    'border-site-border hover:bg-site-muted inline-flex min-h-11 items-center justify-center gap-2 rounded-[var(--site-button-radius)] border px-4 text-sm font-semibold transition disabled:opacity-60',
    FOCUS_RING,
);

export const DANGER_BUTTON = cn(PLAIN_BUTTON, 'text-site-error');

type Value = string | boolean | string[] | File | null;

/** The server's field types as the browser's own inputs. */
const INPUT_TYPES: Partial<Record<AppFormField['type'], string>> = {
    email: 'email',
    url: 'url',
    number: 'number',
    money: 'number',
    date: 'date',
    datetime: 'datetime-local',
};

/** What just happened, where it happened. */
export function Notice({ children }: { children: ReactNode }) {
    return (
        <div role="status" className="border-site-border bg-site-surface rounded-site mb-6 flex items-start gap-3 border p-5 text-left">
            <CheckCircle2 className="text-site-success mt-0.5 size-5 shrink-0" aria-hidden="true" />
            <p className="font-medium">{children}</p>
        </div>
    );
}

/** Why something is not available to this visitor, and what they can do about it. */
export function Hint({ text, link }: { text: string; link: PublicLink | null }) {
    return (
        <div className="border-site-border bg-site-surface rounded-site flex flex-wrap items-center justify-between gap-4 border p-5 text-left">
            <p>{text}</p>
            {link && (
                <SmartLink href={link.url} className={PRIMARY_BUTTON}>
                    {link.label}
                </SmartLink>
            )}
        </div>
    );
}

export function FieldError({ id, children }: { id?: string; children?: string }) {
    return children ? (
        <p id={id} className="text-site-error mt-1 text-sm">
            {children}
        </p>
    ) : null;
}

/**
 * A form for a record or entry. The token says what it is for and which
 * version of the item it started from, so the one it opened with is kept
 * for as long as the form is open.
 */
export function AppForm({ form, onDone, onCancel }: { form: AppFormData; onDone: () => void; onCancel?: () => void }) {
    const id = useId();
    const ref = useRef<HTMLFormElement>(null);
    const [attempt, setAttempt] = useState(0);
    // website_url is the honeypot (App\Services\Forms\FormSubmitter::HONEYPOT).
    const { data, setData, post, processing, errors, transform } = useForm<{
        token: string;
        values: Record<string, Value>;
        removed: string[];
        captcha: string;
        website_url: string;
    }>({
        token: form.token ?? '',
        values: Object.fromEntries(form.fields.map((field) => [field.key, field.value])),
        removed: [],
        captcha: '',
        website_url: '',
    });
    const messages = errors as Record<string, string | undefined>;
    const keys = form.fields.map((field) => field.key);
    // Anything that does not belong to a field shown here is said above the button.
    const general = Object.entries(messages)
        .filter(([name]) => !keys.some((key) => name === `values.${key}` || name.startsWith(`values.${key}.`)))
        .map(([, message]) => message);

    const submit = (event: FormEvent<HTMLFormElement>) => {
        event.preventDefault();
        const captcha = ref.current ? String(new FormData(ref.current).get('cf-turnstile-response') ?? '') : '';
        transform((current) => ({ ...current, captcha }));
        post(form.action, { preserveScroll: true, onSuccess: onDone, onError: () => setAttempt((count) => count + 1) });
    };

    const set = (key: string, value: Value) => setData('values', { ...data.values, [key]: value });

    const keep = (key: string, removed: boolean) =>
        setData('removed', removed ? [...data.removed, key] : data.removed.filter((item) => item !== key));

    const control = (field: AppFormField, common: Record<string, unknown>) => {
        const value = data.values[field.key];

        if (field.type === 'rich_text' || field.key === 'summary') {
            return (
                <textarea
                    {...common}
                    rows={field.type === 'rich_text' ? 8 : 3}
                    value={String(value ?? '')}
                    onChange={(event) => set(field.key, event.target.value)}
                    className={INPUT}
                />
            );
        }

        if (field.type === 'choice' || field.type === 'relationship') {
            const chosen = Array.isArray(value) ? (value[0] ?? '') : String(value ?? '');

            return (
                <select
                    {...common}
                    value={chosen}
                    onChange={(event) =>
                        set(field.key, field.type === 'choice' ? event.target.value : event.target.value === '' ? [] : [event.target.value])
                    }
                    className={INPUT}
                >
                    <option value="">{field.options.length === 0 ? 'Nothing to choose yet' : 'Choose…'}</option>
                    {field.options.map((option) => (
                        <option key={option.value} value={option.value}>
                            {option.label}
                        </option>
                    ))}
                </select>
            );
        }

        if (field.type === 'image' || field.type === 'file') {
            const gone = data.removed.includes(field.key);

            return (
                <div className="space-y-2">
                    {field.file && (
                        <p className="flex flex-wrap items-center gap-x-4 gap-y-1 text-sm">
                            {field.file.url && !gone ? (
                                <a
                                    href={field.file.url}
                                    className={cn('text-site-primary rounded-sm font-medium break-all hover:underline', FOCUS_RING)}
                                >
                                    {field.file.name}
                                </a>
                            ) : (
                                <span className={cn('break-all', gone && 'text-site-text-muted line-through')}>{field.file.name}</span>
                            )}
                            {!field.required && (
                                <label className="flex items-center gap-2">
                                    <input
                                        type="checkbox"
                                        checked={gone}
                                        onChange={(event) => keep(field.key, event.target.checked)}
                                        className={cn('accent-site-primary size-4', FOCUS_RING)}
                                    />
                                    Remove
                                </label>
                            )}
                        </p>
                    )}
                    <input
                        {...common}
                        required={field.required && !field.file}
                        type="file"
                        accept={field.type === 'image' ? 'image/*' : undefined}
                        onChange={(event) => set(field.key, event.target.files?.[0] ?? null)}
                        className={cn(INPUT, 'file:mr-3 file:border-0 file:bg-transparent file:font-semibold')}
                    />
                </div>
            );
        }

        return (
            <input
                {...common}
                type={INPUT_TYPES[field.type] ?? 'text'}
                step={field.type === 'number' || field.type === 'money' ? 'any' : undefined}
                value={String(value ?? '')}
                onChange={(event) => set(field.key, event.target.value)}
                className={INPUT}
            />
        );
    };

    return (
        <form ref={ref} onSubmit={submit} noValidate className="space-y-5 text-left">
            {form.fields.map((field) => {
                const input = `${id}-${field.key}`;
                const message = Object.entries(messages).find(
                    ([name]) => name === `values.${field.key}` || name.startsWith(`values.${field.key}.`),
                )?.[1];
                const describedBy = [field.help && `${input}-help`, message && `${input}-error`].filter(Boolean).join(' ') || undefined;
                const common = {
                    id: input,
                    name: field.key,
                    required: field.required,
                    'aria-invalid': message ? true : undefined,
                    'aria-describedby': describedBy,
                };
                const help = field.help && (
                    <p id={`${input}-help`} className="text-site-text-muted mt-1 text-sm">
                        {field.help}
                    </p>
                );
                const error = <FieldError id={`${input}-error`}>{message}</FieldError>;

                if (field.type === 'boolean') {
                    return (
                        <div key={field.key}>
                            <label className="flex items-start gap-3">
                                <input
                                    {...common}
                                    type="checkbox"
                                    checked={data.values[field.key] === true}
                                    onChange={(event) => set(field.key, event.target.checked)}
                                    className={cn('accent-site-primary mt-1 size-4 shrink-0', FOCUS_RING)}
                                />
                                <span>{field.label}</span>
                            </label>
                            {help}
                            {error}
                        </div>
                    );
                }

                if (field.multiple) {
                    const chosen = (data.values[field.key] as string[] | null) ?? [];

                    return (
                        <fieldset key={field.key} aria-describedby={describedBy}>
                            <legend className="mb-1.5 text-sm font-semibold">
                                {field.label}
                                {field.required && <span className="text-site-error"> *</span>}
                            </legend>
                            <div className="border-site-border rounded-site max-h-56 space-y-2 overflow-y-auto border p-3.5">
                                {field.options.length === 0 && <p className="text-site-text-muted">Nothing to choose yet</p>}
                                {field.options.map((option) => (
                                    <label key={option.value} className="flex items-start gap-3">
                                        <input
                                            type="checkbox"
                                            checked={chosen.includes(option.value)}
                                            onChange={(event) =>
                                                set(
                                                    field.key,
                                                    event.target.checked
                                                        ? [...chosen, option.value]
                                                        : chosen.filter((value) => value !== option.value),
                                                )
                                            }
                                            className={cn('accent-site-primary mt-1 size-4 shrink-0', FOCUS_RING)}
                                        />
                                        <span>{option.label}</span>
                                    </label>
                                ))}
                            </div>
                            {help}
                            {error}
                        </fieldset>
                    );
                }

                return (
                    <div key={field.key}>
                        <label htmlFor={input} className="mb-1.5 block text-sm font-semibold">
                            {field.label}
                            {field.required && <span className="text-site-error"> *</span>}
                        </label>
                        {control(field, common)}
                        {help}
                        {error}
                    </div>
                );
            })}

            {/* Left empty by people; bots that fill every field are ignored. */}
            <div aria-hidden="true" className="absolute -left-[9999px] h-px w-px overflow-hidden">
                <label htmlFor={`${id}-hp`}>Leave this empty</label>
                <input
                    id={`${id}-hp`}
                    type="text"
                    tabIndex={-1}
                    autoComplete="off"
                    value={data.website_url}
                    onChange={(event) => setData('website_url', event.target.value)}
                />
            </div>

            {form.captcha_site_key && <Captcha key={attempt} siteKey={form.captcha_site_key} />}

            {Object.keys(messages).length > 0 && (
                <div role="alert" className="text-site-error text-sm font-medium">
                    {general.length > 0 ? general.map((message, index) => <p key={index}>{message}</p>) : <p>Check the fields marked above.</p>}
                </div>
            )}

            <div className="flex flex-wrap items-center gap-3">
                <button type="submit" disabled={processing || form.token === null} className={PRIMARY_BUTTON}>
                    {processing && <LoaderCircle className="size-4 animate-spin" aria-hidden="true" />}
                    {form.submit_label}
                </button>
                {onCancel && (
                    <button type="button" onClick={onCancel} className={PLAIN_BUTTON}>
                        Cancel
                    </button>
                )}
                {form.token === null && <p className="text-site-text-muted text-sm">Nothing can be sent from a preview.</p>}
            </div>
        </form>
    );
}
