import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { DANGER_BUTTON, FieldError, Hint, INPUT, PLAIN_BUTTON, PRIMARY_BUTTON } from '@/website/app-form';
import { SmartLink } from '@/website/links';
import PublicLayout from '@/website/public-layout';
import { router, useForm, usePage } from '@inertiajs/react';
import { useId, type FormEvent, type ReactNode } from 'react';

interface Role {
    id: number;
    name: string;
    description: string | null;
    joinable: boolean;
}

interface TwoFactor {
    state: 'on' | 'setting_up' | 'off';
    qr_code: string | null;
    recovery_codes: string[];
}

interface Message {
    id: number;
    text: string;
    has_link: boolean;
    unread: boolean;
    date: string | null;
    when: string | null;
}

interface AccountProps {
    document_title: string;
    member: { name: string; email: string };
    /** What the website told this member, newest first. */
    messages: Message[];
    /** App screens this member can open. */
    pages: { title: string; url: string; description: string | null }[];
    roles: Role[];
    joinable: Role[];
    /** Null while staff are signed in as this member. */
    security: { password: boolean; must_change_password: boolean; two_factor: TwoFactor | null } | null;
    can_delete: boolean;
    delete_with: 'password' | 'email';
}

function Section({ id, title, intro, children }: { id?: string; title: string; intro?: string; children: ReactNode }) {
    return (
        <section id={id} aria-labelledby={`${id ?? title}-title`} className="border-site-border scroll-mt-24 border-t pt-8">
            <h2 id={`${id ?? title}-title`} className="font-site-heading text-xl font-semibold">
                {title}
            </h2>
            {intro && <p className="text-site-text-muted mt-1">{intro}</p>}
            <div className="mt-5">{children}</div>
        </section>
    );
}

function Field({
    label,
    error,
    value,
    onChange,
    ...input
}: { label: string; error?: string; value: string; onChange: (value: string) => void } & Pick<
    React.InputHTMLAttributes<HTMLInputElement>,
    'type' | 'autoComplete' | 'inputMode' | 'name'
>) {
    const id = useId();

    return (
        <div>
            <label htmlFor={id} className="mb-1.5 block text-sm font-semibold">
                {label}
            </label>
            <input
                {...input}
                id={id}
                required
                value={value}
                onChange={(event) => onChange(event.target.value)}
                aria-invalid={error ? true : undefined}
                aria-describedby={error ? `${id}-error` : undefined}
                className={INPUT}
            />
            <FieldError id={`${id}-error`}>{error}</FieldError>
        </div>
    );
}

function Profile({ member }: { member: AccountProps['member'] }) {
    const { data, setData, put, processing, errors, recentlySuccessful } = useForm({ name: member.name, email: member.email });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        put('/user/profile-information', { preserveScroll: true, errorBag: 'updateProfileInformation' });
    };

    return (
        <form onSubmit={submit} className="max-w-md space-y-4">
            <Field label="Name" name="name" autoComplete="name" value={data.name} onChange={(value) => setData('name', value)} error={errors.name} />
            <Field
                label="Email"
                name="email"
                type="email"
                autoComplete="email"
                value={data.email}
                onChange={(value) => setData('email', value)}
                error={errors.email}
            />
            <Save processing={processing} saved={recentlySuccessful} />
        </form>
    );
}

function Password() {
    const { data, setData, put, processing, errors, reset, recentlySuccessful } = useForm({
        current_password: '',
        password: '',
        password_confirmation: '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        put('/user/password', { preserveScroll: true, errorBag: 'updatePassword', onSuccess: () => reset() });
    };

    return (
        <form onSubmit={submit} className="max-w-md space-y-4">
            <Field
                label="Current password"
                name="current_password"
                type="password"
                autoComplete="current-password"
                value={data.current_password}
                onChange={(value) => setData('current_password', value)}
                error={errors.current_password}
            />
            <Field
                label="New password"
                name="password"
                type="password"
                autoComplete="new-password"
                value={data.password}
                onChange={(value) => setData('password', value)}
                error={errors.password}
            />
            <Field
                label="New password again"
                name="password_confirmation"
                type="password"
                autoComplete="new-password"
                value={data.password_confirmation}
                onChange={(value) => setData('password_confirmation', value)}
                error={errors.password_confirmation}
            />
            <Save processing={processing} saved={recentlySuccessful} />
        </form>
    );
}

function Save({ processing, saved }: { processing: boolean; saved: boolean }) {
    return (
        <div className="flex items-center gap-4">
            <button type="submit" disabled={processing} className={PRIMARY_BUTTON}>
                Save
            </button>
            <span role="status" className="text-site-text-muted text-sm">
                {saved && 'Saved.'}
            </span>
        </div>
    );
}

function TwoFactorSteps({ twoFactor }: { twoFactor: TwoFactor }) {
    const { data, setData, post, processing, errors, reset } = useForm({ code: '' });
    const { state, qr_code, recovery_codes } = twoFactor;
    const stay = { preserveScroll: true };
    const turnOff = () => router.delete('/user/two-factor-authentication', stay);

    const confirm = (event: FormEvent) => {
        event.preventDefault();
        post('/user/confirmed-two-factor-authentication', {
            ...stay,
            errorBag: 'confirmTwoFactorAuthentication',
            onSuccess: () => reset(),
        });
    };

    const codes = recovery_codes.length > 0 && (
        <div className="mt-6">
            <p>Keep these recovery codes somewhere safe. Each one signs you in once if you lose your phone.</p>
            <ul className="bg-site-surface border-site-border rounded-site mt-3 grid max-w-md gap-1 border p-4 font-mono text-sm sm:grid-cols-2">
                {recovery_codes.map((code) => (
                    <li key={code}>{code}</li>
                ))}
            </ul>
        </div>
    );

    if (state === 'off') {
        return (
            <button type="button" onClick={() => router.post('/user/two-factor-authentication', {}, stay)} className={PLAIN_BUTTON}>
                Set up
            </button>
        );
    }

    if (state === 'on') {
        return (
            <>
                <p>It is on.</p>
                {codes}
                <div className="mt-5 flex flex-wrap gap-3">
                    <button type="button" onClick={() => router.post('/user/two-factor-recovery-codes', {}, stay)} className={PLAIN_BUTTON}>
                        Make new recovery codes
                    </button>
                    <button type="button" onClick={turnOff} className={DANGER_BUTTON}>
                        Turn off
                    </button>
                </div>
            </>
        );
    }

    return (
        <>
            <p>Scan this with your authenticator app, then enter the code it shows.</p>
            {/* Plain shapes only: cleaned on the server (App\Support\QrCodeSvg). */}
            {qr_code && <div className="mt-4 inline-block rounded-lg bg-white p-4" dangerouslySetInnerHTML={{ __html: qr_code }} />}
            <form onSubmit={confirm} className="mt-4 max-w-xs space-y-4">
                <Field
                    label="Code"
                    name="code"
                    inputMode="numeric"
                    autoComplete="one-time-code"
                    value={data.code}
                    onChange={(value) => setData('code', value)}
                    error={errors.code}
                />
                <div className="flex flex-wrap gap-3">
                    <button type="submit" disabled={processing} className={PRIMARY_BUTTON}>
                        Turn on
                    </button>
                    <button type="button" onClick={turnOff} className={PLAIN_BUTTON}>
                        Cancel
                    </button>
                </div>
            </form>
            {codes}
        </>
    );
}

function DeleteAccount({ confirmWith }: { confirmWith: 'password' | 'email' }) {
    const { data, setData, delete: destroy, processing, errors } = useForm({ confirm: '' });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        destroy('/account', { preserveScroll: true });
    };

    return (
        <form onSubmit={submit} className="max-w-md space-y-4">
            <Field
                label={confirmWith === 'password' ? 'Your password, to confirm' : 'Your email address, to confirm'}
                name="confirm"
                type={confirmWith}
                autoComplete={confirmWith === 'password' ? 'current-password' : 'email'}
                value={data.confirm}
                onChange={(value) => setData('confirm', value)}
                error={errors.confirm}
            />
            <button type="submit" disabled={processing} className={DANGER_BUTTON}>
                Delete my account
            </button>
        </form>
    );
}

function Roles({ roles, joinable }: { roles: Role[]; joinable: Role[] }) {
    const row = (role: Role, action: ReactNode) => (
        <li key={role.id} className="border-site-border flex flex-wrap items-center justify-between gap-3 border-b py-3 first:pt-0 last:border-0">
            <div className="min-w-0">
                <p className="font-semibold">{role.name}</p>
                {role.description && <p className="text-site-text-muted text-sm">{role.description}</p>}
            </div>
            {action}
        </li>
    );

    return (
        <ul>
            {roles.map((role) =>
                row(
                    role,
                    role.joinable && (
                        <button
                            type="button"
                            onClick={() => router.delete(`/account/roles/${role.id}`, { preserveScroll: true })}
                            className={PLAIN_BUTTON}
                            aria-label={`Leave ${role.name}`}
                        >
                            Leave
                        </button>
                    ),
                ),
            )}
            {joinable.map((role) =>
                row(
                    role,
                    <button
                        type="button"
                        onClick={() => router.post(`/account/roles/${role.id}`, {}, { preserveScroll: true })}
                        className={PRIMARY_BUTTON}
                        aria-label={`Add ${role.name}`}
                    >
                        Add
                    </button>,
                ),
            )}
        </ul>
    );
}

function Messages({ messages }: { messages: Message[] }) {
    return (
        <>
            <ul>
                {messages.map((message) => (
                    <li
                        key={message.id}
                        className="border-site-border flex flex-wrap items-center justify-between gap-3 border-b py-3 first:pt-0 last:border-0"
                    >
                        <div className="min-w-0">
                            <p className={cn('break-words whitespace-pre-line', message.unread && 'font-semibold')}>
                                {message.unread && <span className="text-site-primary">New: </span>}
                                {message.text}
                            </p>
                            {message.when && (
                                <time dateTime={message.date ?? undefined} className="text-site-text-muted text-sm">
                                    {message.when}
                                </time>
                            )}
                        </div>
                        {message.has_link && (
                            <button type="button" onClick={() => router.post(`/account/messages/${message.id}`)} className={PLAIN_BUTTON}>
                                Open<span className="sr-only">: {message.text}</span>
                            </button>
                        )}
                    </li>
                ))}
            </ul>
            {messages.some((message) => message.unread) && (
                <button
                    type="button"
                    onClick={() => router.post('/account/messages/read', {}, { preserveScroll: true })}
                    className={cn(PLAIN_BUTTON, 'mt-5')}
                >
                    Mark all as read
                </button>
            )}
        </>
    );
}

export default function WebsiteAccount({
    document_title,
    member,
    messages,
    pages,
    roles,
    joinable,
    security,
    can_delete,
    delete_with,
}: AccountProps) {
    const { status, features } = usePage<SharedData>().props;

    return (
        <PublicLayout title={document_title}>
            <div className="max-w-site-content mx-auto space-y-10 px-6 py-14 md:py-20">
                <header className="flex flex-wrap items-end justify-between gap-4">
                    <div className="min-w-0">
                        <h1 className="font-site-heading text-4xl font-bold tracking-tight">Your account</h1>
                        <p className="text-site-text-muted mt-2 break-words">
                            {member.name} · {member.email}
                        </p>
                    </div>
                    <button type="button" onClick={() => router.post('/logout')} className={PLAIN_BUTTON}>
                        Sign out
                    </button>
                </header>

                {security?.must_change_password && <Hint text="Choose a new password to continue." link={null} />}

                {pages.length > 0 && (
                    <ul className="grid gap-4 sm:grid-cols-2">
                        {pages.map((page) => (
                            <li key={page.url}>
                                <SmartLink
                                    href={page.url}
                                    className="border-site-border bg-site-surface rounded-site hover:border-site-primary block h-full border p-5"
                                >
                                    <span className="font-semibold">{page.title}</span>
                                    {page.description && <span className="text-site-text-muted mt-1 block text-sm">{page.description}</span>}
                                </SmartLink>
                            </li>
                        ))}
                    </ul>
                )}

                {messages.length > 0 && (
                    <Section id="messages" title="Messages">
                        <Messages messages={messages} />
                    </Section>
                )}

                {(roles.length > 0 || joinable.length > 0) && (
                    <Section id="roles" title="Your roles" intro="They decide which pages you can open.">
                        <Roles roles={roles} joinable={joinable} />
                    </Section>
                )}

                {security && (
                    <Section id="profile" title="Name and email">
                        <Profile member={member} />
                    </Section>
                )}
                {security?.password && (
                    <Section id="password" title="Password">
                        <Password />
                    </Section>
                )}
                {security?.two_factor && (
                    <Section id="two-factor" title="Two-step sign-in" intro="A code from your phone besides your password.">
                        <TwoFactorSteps key={`${security.two_factor.state}-${status ?? ''}`} twoFactor={security.two_factor} />
                    </Section>
                )}

                {can_delete && (
                    <Section
                        id="delete"
                        title="Delete your account"
                        intro={`You can no longer sign in or open what you sent in.${features.billing ? ' Any paid plan ends straight away and is not charged again.' : ''} This cannot be undone.`}
                    >
                        <DeleteAccount confirmWith={delete_with} />
                    </Section>
                )}
            </div>
        </PublicLayout>
    );
}
