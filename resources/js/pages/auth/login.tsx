import InputError from '@/components/input-error';
import SocialLogins from '@/components/social-logins';
import TextLink from '@/components/text-link';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AuthLayout from '@/layouts/auth-layout';
import { moveWithArrowKeys } from '@/lib/arrow-keys';
import { cn } from '@/lib/utils';
import type { SharedData } from '@/types';
import { Head, useForm, usePage } from '@inertiajs/react';
import { LoaderCircle, Mail } from 'lucide-react';
import { cloneElement, isValidElement, useState, type FormEventHandler, type ReactElement, type ReactNode } from 'react';

type Tab = 'sign-in' | 'register';
type Method = 'password' | 'email';

interface LoginProps {
    /** "register" opens the Create account tab, "email" the emailed-code form, "code" the code step. */
    mode?: string | null;
    canResetPassword: boolean;
    /** The address a code was just sent to. */
    codeSentTo?: string | null;
    status?: string | null;
}

/**
 * The one page for signing in and creating an account: by password, by a
 * code sent by email, or with a social account, as Site Settings allow.
 */
export default function Login({ mode, canResetPassword, codeSentTo, status }: LoginProps) {
    const { features } = usePage<SharedData>().props;
    const passwords = features.password_login;
    const emailCodes = features.magic_link;
    const canRegister = features.registration;

    const [tabChoice, setTab] = useState<Tab>(mode === 'register' && canRegister ? 'register' : 'sign-in');
    const [method, setMethod] = useState<Method>(passwords && (mode !== 'email' || !emailCodes) ? 'password' : 'email');
    const [changingEmail, setChangingEmail] = useState(false);

    // Create account is a tab only with passwords. An emailed code signs in
    // and signs up with the same form, so that view is just Sign in.
    const usingPassword = (method === 'password' && passwords) || !emailCodes;
    const tab: Tab = usingPassword ? tabChoice : 'sign-in';

    const enteringCode = emailCodes && mode === 'code' && !!codeSentTo && !changingEmail;

    const switchTab = (next: Tab) => {
        setTab(next);
        setChangingEmail(true);
    };

    let title = tab === 'register' ? 'Create your account' : 'Welcome back';
    // The tabs already say what each form is for; only the code step needs a line.
    let description = '';

    if (enteringCode) {
        title = 'Check your email';
        description = `We sent a 6-digit code to ${codeSentTo}.`;
    }

    return (
        <AuthLayout title={title} description={description}>
            <Head title={tab === 'register' ? 'Create an account' : 'Sign in'} />

            {status && (
                <div
                    role="status"
                    className="mb-4 rounded-lg bg-emerald-50 px-3 py-2 text-center text-sm font-medium text-emerald-800 dark:bg-emerald-950 dark:text-emerald-200"
                >
                    {status}
                </div>
            )}

            {enteringCode && codeSentTo ? (
                <CodeForm email={codeSentTo} onChangeEmail={() => setChangingEmail(true)} />
            ) : (
                <div className="flex flex-col gap-4">
                    {canRegister && usingPassword && <Tabs value={tab} onChange={switchTab} />}

                    {tab === 'register' && features.registration_approval && (
                        <p className="text-muted-foreground rounded-lg border px-3 py-2 text-xs">
                            New accounts join a waiting list. We will email you once yours is approved.
                        </p>
                    )}

                    {usingPassword ? (
                        tab === 'register' ? (
                            <RegisterForm />
                        ) : (
                            <PasswordForm canResetPassword={canResetPassword} />
                        )
                    ) : (
                        <>
                            <EmailForm defaultEmail={codeSentTo ?? ''} onSent={() => setChangingEmail(false)} />
                            {canRegister && (
                                <p className="text-muted-foreground text-center text-xs">
                                    New here? Enter your email and the code creates your account.
                                    {features.registration_approval && ' New accounts join a waiting list until approved.'}
                                </p>
                            )}
                        </>
                    )}

                    {passwords && emailCodes && (
                        <button
                            type="button"
                            onClick={() => setMethod(method === 'password' ? 'email' : 'password')}
                            className="text-muted-foreground hover:text-foreground text-center text-sm underline underline-offset-4"
                        >
                            {method === 'password'
                                ? tab === 'register'
                                    ? 'Sign up with a code sent by email instead'
                                    : 'Email me a sign-in code instead'
                                : 'Use a password instead'}
                        </button>
                    )}

                    <SocialLogins providers={features.social_providers} />
                </div>
            )}
        </AuthLayout>
    );
}

function Tabs({ value, onChange }: { value: Tab; onChange: (tab: Tab) => void }) {
    const tabs: { id: Tab; label: string }[] = [
        { id: 'sign-in', label: 'Sign in' },
        { id: 'register', label: 'Create account' },
    ];

    return (
        <div
            role="tablist"
            aria-label="Sign in or create an account"
            onKeyDown={moveWithArrowKeys}
            className="bg-muted grid grid-cols-2 rounded-lg p-1"
        >
            {tabs.map((tab) => (
                <button
                    key={tab.id}
                    type="button"
                    role="tab"
                    aria-selected={value === tab.id}
                    tabIndex={value === tab.id ? 0 : -1}
                    onClick={() => onChange(tab.id)}
                    className={cn(
                        'rounded-md px-3 py-1.5 text-sm font-medium transition',
                        value === tab.id ? 'bg-background text-foreground shadow-sm' : 'text-muted-foreground hover:text-foreground',
                    )}
                >
                    {tab.label}
                </button>
            ))}
        </div>
    );
}

function Field({ id, label, error, aside, children }: { id: string; label: string; error?: string; aside?: ReactNode; children: ReactNode }) {
    return (
        <div className="grid gap-1.5">
            <div className="flex items-center">
                <Label htmlFor={id}>{label}</Label>
                {aside && <div className="ml-auto text-sm">{aside}</div>}
            </div>
            {isValidElement(children) && error
                ? cloneElement(children as ReactElement<Record<string, unknown>>, { 'aria-invalid': true, 'aria-describedby': `${id}-error` })
                : children}
            <InputError id={`${id}-error`} message={error} />
        </div>
    );
}

function Submit({ processing, children }: { processing: boolean; children: ReactNode }) {
    return (
        <Button type="submit" className="w-full" disabled={processing}>
            {processing && <LoaderCircle className="size-4 animate-spin" />}
            {children}
        </Button>
    );
}

function PasswordForm({ canResetPassword }: { canResetPassword: boolean }) {
    const { data, setData, post, processing, errors, reset } = useForm({ login: '', password: '', remember: false });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('login'), { preserveState: true, onFinish: () => reset('password') });
    };

    return (
        <form className="grid gap-3.5" onSubmit={submit}>
            <Field id="login" label="Email or phone number" error={errors.login}>
                <Input
                    id="login"
                    required
                    autoFocus
                    autoComplete="username"
                    value={data.login}
                    onChange={(e) => setData('login', e.target.value)}
                    placeholder="email@example.com"
                />
            </Field>

            <Field
                id="password"
                label="Password"
                error={errors.password}
                aside={canResetPassword && <TextLink href={route('password.request')}>Forgot password?</TextLink>}
            >
                <Input
                    id="password"
                    type="password"
                    required
                    autoComplete="current-password"
                    value={data.password}
                    onChange={(e) => setData('password', e.target.value)}
                />
            </Field>

            <div className="flex items-center gap-3">
                <Checkbox id="remember" checked={data.remember} onCheckedChange={(checked) => setData('remember', checked === true)} />
                <Label htmlFor="remember">Keep me signed in on this device</Label>
            </div>

            <Submit processing={processing}>Sign in</Submit>
        </form>
    );
}

function RegisterForm() {
    const { data, setData, post, processing, errors, reset } = useForm({
        name: '',
        email: '',
        password: '',
        password_confirmation: '',
    });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('register'), { preserveState: true, onFinish: () => reset('password', 'password_confirmation') });
    };

    return (
        <form className="grid gap-3.5" onSubmit={submit}>
            <Field id="name" label="Name" error={errors.name}>
                <Input id="name" required autoFocus autoComplete="name" value={data.name} onChange={(e) => setData('name', e.target.value)} />
            </Field>

            <Field id="register-email" label="Email address" error={errors.email}>
                <Input
                    id="register-email"
                    type="email"
                    required
                    autoComplete="email"
                    value={data.email}
                    onChange={(e) => setData('email', e.target.value)}
                    placeholder="email@example.com"
                />
            </Field>

            <div className="grid gap-3.5 sm:grid-cols-2">
                <Field id="new-password" label="Password" error={errors.password}>
                    <Input
                        id="new-password"
                        type="password"
                        required
                        autoComplete="new-password"
                        value={data.password}
                        onChange={(e) => setData('password', e.target.value)}
                    />
                </Field>

                <Field id="password_confirmation" label="Repeat password" error={errors.password_confirmation}>
                    <Input
                        id="password_confirmation"
                        type="password"
                        required
                        autoComplete="new-password"
                        value={data.password_confirmation}
                        onChange={(e) => setData('password_confirmation', e.target.value)}
                    />
                </Field>
            </div>

            <Submit processing={processing}>Create account</Submit>
        </form>
    );
}

/** Ask for a code by email. A new address gets an account once its code is used, while registration is open. */
function EmailForm({ defaultEmail, onSent }: { defaultEmail: string; onSent: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ email: defaultEmail });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('magic.send'), { preserveState: true, onSuccess: onSent });
    };

    return (
        <form className="grid gap-3.5" onSubmit={submit}>
            <Field id="code-email" label="Email address" error={errors.email}>
                <Input
                    id="code-email"
                    type="email"
                    required
                    autoFocus
                    autoComplete="email"
                    value={data.email}
                    onChange={(e) => setData('email', e.target.value)}
                    placeholder="email@example.com"
                />
            </Field>

            <Submit processing={processing}>
                <Mail className="size-4" aria-hidden="true" />
                Email me a sign-in code
            </Submit>
        </form>
    );
}

/** Type the 6-digit code from the email (the link in it works too). */
function CodeForm({ email, onChangeEmail }: { email: string; onChangeEmail: () => void }) {
    const { data, setData, post, processing, errors } = useForm({ email, code: '', remember: false });
    const resend = useForm({ email });

    const submit: FormEventHandler = (e) => {
        e.preventDefault();
        post(route('magic.confirm'), { preserveState: true });
    };

    return (
        <div className="grid gap-4">
            <form className="grid gap-3.5" onSubmit={submit}>
                <Field id="code" label="Sign-in code" error={errors.code || errors.email}>
                    <Input
                        id="code"
                        required
                        autoFocus
                        inputMode="numeric"
                        autoComplete="one-time-code"
                        pattern="[0-9]{6}"
                        maxLength={6}
                        value={data.code}
                        onChange={(e) => setData('code', e.target.value.replace(/\D/g, ''))}
                        placeholder="123456"
                        className="text-center font-mono text-2xl tracking-[0.5em]"
                    />
                </Field>

                <div className="flex items-center gap-3">
                    <Checkbox id="keep" checked={data.remember} onCheckedChange={(checked) => setData('remember', checked === true)} />
                    <Label htmlFor="keep">Keep me signed in on this device</Label>
                </div>

                <Submit processing={processing}>Sign in</Submit>
            </form>

            <p className="text-muted-foreground text-center text-sm">
                Or click the button in the email. No email? Check spam, or{' '}
                <button
                    type="button"
                    disabled={resend.processing}
                    onClick={() => resend.post(route('magic.send'), { preserveState: true })}
                    className="hover:text-foreground underline underline-offset-4"
                >
                    send a new code
                </button>
                .
            </p>

            <button
                type="button"
                onClick={onChangeEmail}
                className="text-muted-foreground hover:text-foreground text-sm underline underline-offset-4"
            >
                Use a different email
            </button>
        </div>
    );
}
