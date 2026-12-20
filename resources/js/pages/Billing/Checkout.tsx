import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { moveWithArrowKeys } from '@/lib/arrow-keys';
import { cn } from '@/lib/utils';
import { formatBillingPrice } from '@/modules/billing/lib/format';
import { billingJsonRequest } from '@/modules/billing/lib/request';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, router, usePage } from '@inertiajs/react';
import { CardElement, Elements, useElements, useStripe } from '@stripe/react-stripe-js';
import { loadStripe } from '@stripe/stripe-js';
import { Bitcoin, Building2, CreditCard, Landmark, Lock } from 'lucide-react';
import React, { useMemo, useState } from 'react';

interface Plan {
    id: number;
    name: string;
    description: string;
}

interface Price {
    id: number;
    amount: number;
    interval: string;
    trial_days: number;
}

type GatewayKey = 'stripe' | 'paystack' | 'bank' | 'crypto';

interface Props {
    plan: Plan;
    price: Price;
    interval: string;
    currency: string;
    gateways: { key: GatewayKey; label: string }[];
    publishableKey: string | null;
    renewing: { id: number; plan: string | null; ends_at: string; changes_plan: boolean } | null;
    eachPeriod: boolean;
}

interface SubscribeResponse {
    success?: boolean;
    redirect?: string;
    error?: string;
    message?: string;
    errors?: Record<string, string[]>;
    requiresAction?: boolean;
    clientSecret?: string;
    paymentIntentStatus?: string;
}

const GATEWAY_ICONS: Record<GatewayKey, typeof CreditCard> = { stripe: CreditCard, paystack: Landmark, bank: Building2, crypto: Bitcoin };

function errorText(data: SubscribeResponse, fallback: string) {
    return data.error || data.message || (data.errors ? Object.values(data.errors).flat().join(' ') : null) || fallback;
}

/** Card entry for Stripe; must render inside <Elements>. */
function StripeCardPayment({
    plan,
    interval,
    label,
    onError,
}: {
    plan: Plan;
    interval: string;
    label: string;
    onError: (message: string | null) => void;
}) {
    const stripe = useStripe();
    const elements = useElements();
    const [name, setName] = useState('');
    const [busy, setBusy] = useState(false);

    const submit = async (event: React.FormEvent) => {
        event.preventDefault();
        onError(null);

        const card = elements?.getElement(CardElement);

        if (!stripe || !card) {
            onError('The card form is still loading. Please try again in a moment.');
            return;
        }

        setBusy(true);

        try {
            const result = await stripe.createPaymentMethod({ type: 'card', card, billing_details: { name } });

            if (result.error || !result.paymentMethod) {
                onError(result.error?.message || 'We could not verify the card details.');
                return;
            }

            const data = await billingJsonRequest<SubscribeResponse>(route('subscribe'), {
                method: 'POST',
                body: { plan_id: plan.id, interval, payment_method: result.paymentMethod.id },
            });

            if (!data.success) {
                onError(errorText(data, 'The payment could not be processed.'));
                return;
            }

            const needsConfirmation =
                Boolean(data.requiresAction) || ['requires_action', 'requires_confirmation'].includes(data.paymentIntentStatus ?? '');

            if (needsConfirmation && data.clientSecret) {
                const confirmation = await stripe.confirmCardPayment(data.clientSecret);

                if (confirmation.error) {
                    onError(confirmation.error.message || 'Payment confirmation failed.');
                    return;
                }
            }

            window.location.href = data.redirect ?? route('subscriptions.index');
        } catch (error) {
            onError(error instanceof Error ? error.message : 'Something went wrong.');
        } finally {
            setBusy(false);
        }
    };

    return (
        <form onSubmit={submit} className="space-y-5">
            <div className="space-y-2">
                <label htmlFor="cardholder" className="text-sm font-medium">
                    Name on card
                </label>
                <input
                    id="cardholder"
                    value={name}
                    onChange={(event) => setName(event.target.value)}
                    autoComplete="cc-name"
                    required
                    className="border-input bg-background focus-visible:ring-ring h-10 w-full rounded-md border px-3 text-sm focus-visible:ring-2 focus-visible:outline-none"
                />
            </div>
            <div className="space-y-2">
                <span className="text-sm font-medium">Card details</span>
                <div className="border-input bg-background focus-within:ring-ring rounded-md border px-3 py-3 focus-within:ring-2">
                    <CardElement options={{ hidePostalCode: true, style: { base: { fontSize: '15px' } } }} />
                </div>
            </div>
            <Button type="submit" className="w-full" size="lg" disabled={busy || !stripe}>
                <Lock className="size-4" aria-hidden="true" />
                {busy ? 'Processing…' : label}
            </Button>
        </form>
    );
}

function ManualPayment({
    plan,
    interval,
    method,
    renew,
    onError,
}: {
    plan: Plan;
    interval: string;
    method: 'bank' | 'crypto';
    renew: number | null;
    onError: (message: string | null) => void;
}) {
    const [busy, setBusy] = useState(false);

    const start = () => {
        onError(null);
        setBusy(true);
        router.post(
            route('billing.payments.store'),
            { plan_id: plan.id, interval, method, renew },
            {
                onError: (errors) => onError(Object.values(errors).join(' ') || 'We could not start the payment.'),
                onFinish: () => setBusy(false),
            },
        );
    };

    return (
        <div className="space-y-5">
            <p className="text-muted-foreground text-sm">
                {method === 'bank'
                    ? 'You will get our bank details and a reference to quote. Your plan starts once we confirm the transfer.'
                    : 'You will get our wallet addresses and a reference. Your plan starts once we confirm the transaction.'}
            </p>
            <Button type="button" className="w-full" size="lg" disabled={busy} onClick={start}>
                {busy ? 'One moment…' : method === 'bank' ? 'Get bank details' : 'Get wallet details'}
            </Button>
        </div>
    );
}

function PaystackPayment({
    plan,
    interval,
    label,
    renew,
    eachPeriod,
    onError,
}: {
    plan: Plan;
    interval: string;
    label: string;
    renew: number | null;
    eachPeriod: boolean;
    onError: (message: string | null) => void;
}) {
    const [busy, setBusy] = useState(false);

    const start = async () => {
        onError(null);
        setBusy(true);

        try {
            const data = await billingJsonRequest<SubscribeResponse>(route('billing.paystack.initialize'), {
                method: 'POST',
                body: { plan_id: plan.id, interval, renew },
            });

            if (!data.success || !data.redirect) {
                onError(errorText(data, 'We could not start the payment.'));
                setBusy(false);
                return;
            }

            window.location.href = data.redirect;
        } catch (error) {
            onError(error instanceof Error ? error.message : 'Something went wrong.');
            setBusy(false);
        }
    };

    return (
        <div className="space-y-5">
            <p className="text-muted-foreground text-sm">
                You will continue to Paystack to pay by card, bank transfer, USSD or mobile money, then come straight back here.
                {eachPeriod && ' This is a one-off payment: your card is not saved and nothing renews automatically.'}
            </p>
            <Button type="button" className="w-full" size="lg" disabled={busy} onClick={start}>
                <Lock className="size-4" aria-hidden="true" />
                {busy ? 'Opening Paystack…' : label}
            </Button>
        </div>
    );
}

function FreePlan({ plan, interval, onError }: { plan: Plan; interval: string; onError: (message: string | null) => void }) {
    const [busy, setBusy] = useState(false);

    const start = async () => {
        onError(null);
        setBusy(true);

        try {
            const data = await billingJsonRequest<SubscribeResponse>(route('subscribe'), { method: 'POST', body: { plan_id: plan.id, interval } });

            if (!data.success) {
                onError(errorText(data, 'We could not start the free plan.'));
                return;
            }

            window.location.href = data.redirect ?? route('subscriptions.index');
        } catch (error) {
            onError(error instanceof Error ? error.message : 'Something went wrong.');
        } finally {
            setBusy(false);
        }
    };

    return (
        <Button type="button" className="w-full" size="lg" disabled={busy} onClick={start}>
            {busy ? 'Starting…' : 'Start free plan'}
        </Button>
    );
}

export default function CheckoutPage({ plan, price, interval, currency, gateways, publishableKey, renewing, eachPeriod }: Props) {
    const stripePromise = useMemo(() => (publishableKey ? loadStripe(publishableKey) : null), [publishableKey]);
    const [gateway, setGateway] = useState<GatewayKey | null>(gateways[0]?.key ?? null);
    const flashError = usePage<SharedData>().props.error ?? null;
    const [error, setError] = useState<string | null>(flashError);
    const isFree = price.amount === 0;
    const amount = formatBillingPrice(price.amount, currency);
    const per = interval === 'annually' ? 'year' : 'month';
    // A bank transfer or crypto payment always covers one period, whatever the cards do.
    const automatic = !isFree && !eachPeriod && (gateway === 'stripe' || gateway === 'paystack');
    const trialDays = automatic && gateway === 'stripe' ? price.trial_days : 0;
    const payLabel = eachPeriod ? `Pay ${amount} for one ${per}` : `Pay ${amount} per ${per}`;
    const renew = renewing?.id ?? null;

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Overview', href: route('dashboard') },
        { title: 'Plans', href: route('pricing.show') },
        { title: 'Checkout', href: '#' },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Checkout" />

            <div className="grid w-full gap-6 lg:grid-cols-5">
                <div className="space-y-6 lg:col-span-3">
                    <div>
                        <h1 className="font-site-heading text-2xl font-bold tracking-tight">
                            {isFree
                                ? 'Start your free plan'
                                : renewing
                                  ? renewing.changes_plan
                                      ? 'Change your plan'
                                      : 'Renew your subscription'
                                  : 'Complete your subscription'}
                        </h1>
                        <p className="text-muted-foreground mt-1 text-sm">
                            {isFree
                                ? 'No payment details needed.'
                                : renewing
                                  ? renewing.changes_plan
                                      ? `This plan starts as soon as you pay. The time left on ${renewing.plan ?? 'your current plan'} is turned into extra days at this plan's price.`
                                      : `Pay for the next ${per}. It starts when your current period ends on ${new Date(renewing.ends_at).toLocaleDateString()}.`
                                  : 'Payments are processed securely. We never see or store your card number.'}
                        </p>
                    </div>

                    {error && (
                        <div role="alert" className="border-destructive/30 bg-destructive/5 text-destructive rounded-lg border p-4 text-sm">
                            {error}
                        </div>
                    )}

                    <Card>
                        <CardHeader>
                            <CardTitle>{isFree ? 'Confirm' : 'Payment method'}</CardTitle>
                            {!isFree && gateways.length > 1 && <CardDescription>Choose how you would like to pay.</CardDescription>}
                        </CardHeader>
                        <CardContent className="space-y-6">
                            {isFree ? (
                                <FreePlan plan={plan} interval={interval} onError={setError} />
                            ) : (
                                <>
                                    {gateways.length > 1 && (
                                        <div
                                            role="radiogroup"
                                            aria-label="Payment method"
                                            onKeyDown={moveWithArrowKeys}
                                            className="grid gap-3 sm:grid-cols-2"
                                        >
                                            {gateways.map((option) => {
                                                const Icon = GATEWAY_ICONS[option.key];

                                                return (
                                                    <button
                                                        key={option.key}
                                                        type="button"
                                                        role="radio"
                                                        aria-checked={gateway === option.key}
                                                        tabIndex={gateway === option.key ? 0 : -1}
                                                        onClick={() => setGateway(option.key)}
                                                        className={cn(
                                                            'focus-visible:ring-ring flex items-start gap-3 rounded-lg border p-4 text-left text-sm transition focus-visible:ring-2 focus-visible:outline-none',
                                                            gateway === option.key
                                                                ? 'border-primary bg-primary/5 ring-primary/20 ring-2'
                                                                : 'hover:bg-muted',
                                                        )}
                                                    >
                                                        <Icon
                                                            className={cn('mt-0.5 size-5 shrink-0', gateway === option.key && 'text-primary')}
                                                            aria-hidden="true"
                                                        />
                                                        <span className="font-medium">{option.label}</span>
                                                    </button>
                                                );
                                            })}
                                        </div>
                                    )}

                                    {gateway === 'stripe' && stripePromise && (
                                        <Elements stripe={stripePromise}>
                                            <StripeCardPayment plan={plan} interval={interval} label={payLabel} onError={setError} />
                                        </Elements>
                                    )}
                                    {gateway === 'paystack' && (
                                        <PaystackPayment
                                            plan={plan}
                                            interval={interval}
                                            label={payLabel}
                                            renew={renew}
                                            eachPeriod={eachPeriod}
                                            onError={setError}
                                        />
                                    )}
                                    {(gateway === 'bank' || gateway === 'crypto') && (
                                        <ManualPayment plan={plan} interval={interval} method={gateway} renew={renew} onError={setError} />
                                    )}
                                    {gateway === null && (
                                        <p className="text-muted-foreground text-sm">Online payments are not available at the moment.</p>
                                    )}
                                </>
                            )}
                        </CardContent>
                    </Card>
                </div>

                <Card className="h-fit lg:col-span-2">
                    <CardHeader>
                        <CardTitle>Summary</CardTitle>
                    </CardHeader>
                    <CardContent className="space-y-4 text-sm">
                        <div>
                            <p className="font-semibold">{plan.name}</p>
                            {plan.description && <p className="text-muted-foreground mt-1">{plan.description}</p>}
                        </div>
                        <dl className="space-y-2 border-t pt-4">
                            <div className="flex justify-between">
                                <dt className="text-muted-foreground">Billed</dt>
                                <dd>
                                    {isFree
                                        ? 'Free'
                                        : automatic
                                          ? interval === 'annually'
                                              ? 'Every year'
                                              : 'Every month'
                                          : `One ${per}, renewed by you`}
                                </dd>
                            </div>
                            {trialDays > 0 && (
                                <div className="flex justify-between">
                                    <dt className="text-muted-foreground">Free trial</dt>
                                    <dd>{trialDays} days</dd>
                                </div>
                            )}
                            <div className="flex justify-between border-t pt-3 text-base font-semibold">
                                <dt>Total</dt>
                                <dd>
                                    {amount}
                                    <span className="text-muted-foreground text-sm font-normal"> / {per}</span>
                                </dd>
                            </div>
                        </dl>
                        <div className="text-muted-foreground space-y-2 text-sm">
                            {automatic && (
                                <p className="text-foreground">
                                    {trialDays > 0 ? `Free for ${trialDays} days. After that the` : 'The'} plan renews by itself every {per} for{' '}
                                    {amount} until you cancel.
                                </p>
                            )}
                            {!isFree && !automatic && <p>You pay once. The plan does not renew by itself.</p>}
                            <p>Cancel any time from your dashboard. You keep access until the end of the period you paid for.</p>
                        </div>
                    </CardContent>
                </Card>
            </div>
        </AppLayout>
    );
}
