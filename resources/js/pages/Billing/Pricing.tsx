import { EmptyState, Panel } from '@/components/member/panel';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '@/components/ui/card';
import AppLayout from '@/layouts/app-layout';
import { PlanFeatureList } from '@/modules/billing/components/PlanFeatureList';
import { annualSavingPercent, formatBillingPrice } from '@/modules/billing/lib/format';
import { billingJsonRequest } from '@/modules/billing/lib/request';
import { type BreadcrumbItem, type SharedData } from '@/types';
import { Head, usePage } from '@inertiajs/react';
import { ChevronDown, CreditCard, HelpCircle } from 'lucide-react';
import React from 'react';

interface Plan {
    id: number;
    slug: string;
    name: string;
    description: string;
    sort_order: number;
    is_active: boolean;
    is_most_popular: boolean;
    cta_type: 'subscribe' | 'contact';
    contact_url: string | null;
    contact_button_text: string | null;
    prices: Price[];
    features: Feature[];
}

interface Price {
    id: number;
    plan_id: number;
    interval: 'monthly' | 'annually';
    amount: number;
    trial_days: number;
    stripe_price_id: string | null;
    is_active: boolean;
}

interface Feature {
    id: number;
    plan_id: number;
    feature_key: string;
    feature_name: string;
    description: string | null;
    value: string | null;
}

interface Subscription {
    id: number;
    plan_id: number;
    status: string;
}

interface PricingPageContent {
    heading: string;
    intro: string | null;
    faq_enabled: boolean;
    faq_heading: string;
    faq: { question: string; answer: string }[];
}

interface Props {
    content: PricingPageContent;
    plans: Plan[];
    userSubscription: Subscription | null;
    paymentsAvailable: boolean;
    currency: string;
}

interface SubscribeResponse {
    success?: boolean;
    redirect?: string;
    error?: string;
}

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Dashboard', href: '/dashboard' },
    { title: 'Pricing', href: '/billing/pricing' },
];

export default function PricingPage({ content, plans, userSubscription, paymentsAvailable, currency }: Props) {
    const { auth } = usePage<SharedData>().props;
    const isAuthenticated = Boolean(auth?.user);
    const [billingInterval, setBillingInterval] = React.useState<'monthly' | 'annually'>('monthly');
    const [subscribingPlanId, setSubscribingPlanId] = React.useState<number | null>(null);
    const [subscribeError, setSubscribeError] = React.useState<string | null>(null);

    const handleSubscribe = async (plan: Plan) => {
        const price = plan.prices.find((p) => p.interval === billingInterval);

        if (!price) {
            setSubscribeError('This plan is not available for the selected billing interval.');
            return;
        }

        if (!isAuthenticated || price.amount > 0) {
            window.location.href = route('checkout.show', {
                plan_id: plan.id,
                interval: billingInterval,
            });
            return;
        }

        setSubscribingPlanId(plan.id);
        setSubscribeError(null);

        try {
            const data = await billingJsonRequest<SubscribeResponse>(route('subscribe'), {
                method: 'POST',
                body: {
                    plan_id: plan.id,
                    interval: billingInterval,
                },
            });

            if (!data.success) {
                setSubscribeError(data.error || 'Unable to activate the free plan.');
                return;
            }

            if (!data.redirect) {
                setSubscribeError('Subscription completed, but no redirect was provided. Please refresh the page.');
                return;
            }

            window.location.href = data.redirect;
        } catch (error) {
            setSubscribeError(error instanceof Error ? error.message : 'Unable to activate the free plan.');
        } finally {
            setSubscribingPlanId(null);
        }
    };

    const sortedPlans = [...plans].sort((a, b) => a.sort_order - b.sort_order);
    const savings = sortedPlans.map((plan) => annualSavingPercent(plan.prices)).filter((percent): percent is number => percent !== null);
    const bestSaving = savings.length > 0 ? Math.max(...savings) : null;
    const sameSaving = savings.length === sortedPlans.filter((plan) => plan.prices.length > 0).length && new Set(savings).size === 1;
    const highlightedPlanId = sortedPlans.find((plan) => plan.is_most_popular)?.id;

    const pricingContent = (
        <div className={isAuthenticated ? '' : 'min-h-screen bg-gradient-to-br from-slate-50 to-slate-100 px-4 py-12 sm:px-6 lg:px-8'}>
            <div className={isAuthenticated ? '' : 'mx-auto max-w-7xl'}>
                <div className={isAuthenticated ? '' : 'mb-12 text-center'}>
                    {!isAuthenticated && (
                        <>
                            <h1 className="text-foreground mb-4 text-4xl font-bold">{content.heading}</h1>
                            {content.intro && <p className="text-muted-foreground mb-8 text-xl">{content.intro}</p>}
                        </>
                    )}

                    {(sortedPlans.length > 0 || !isAuthenticated) && (
                        <div
                            className={`border-border bg-background/80 inline-flex items-center rounded-full border p-1 shadow-xs ${isAuthenticated ? '' : 'mt-6'}`}
                        >
                            <span className={`text-sm font-medium ${billingInterval === 'monthly' ? 'text-foreground' : 'text-muted-foreground'}`}>
                                <button
                                    onClick={() => setBillingInterval('monthly')}
                                    className={`rounded-full px-4 py-1.5 transition ${billingInterval === 'monthly' ? 'bg-foreground text-background shadow-sm' : 'text-muted-foreground hover:text-foreground'}`}
                                >
                                    Monthly
                                </button>
                            </span>
                            <span className={`text-sm font-medium ${billingInterval === 'annually' ? 'text-foreground' : 'text-muted-foreground'}`}>
                                <button
                                    onClick={() => setBillingInterval('annually')}
                                    className={`rounded-full px-4 py-1.5 transition ${billingInterval === 'annually' ? 'bg-foreground text-background shadow-sm' : 'text-muted-foreground hover:text-foreground'}`}
                                >
                                    Annually
                                </button>
                            </span>
                            {bestSaving !== null && (
                                <Badge className="ml-2 bg-emerald-100 text-emerald-800">
                                    {sameSaving ? `Save ${bestSaving}%` : `Save up to ${bestSaving}%`}
                                </Badge>
                            )}
                        </div>
                    )}
                </div>

                {isAuthenticated && sortedPlans.length === 0 && (
                    <EmptyState icon={CreditCard} tone="amber" title="No plans yet" className="mt-5">
                        Plans will show here as soon as they are published.
                    </EmptyState>
                )}

                <div className={`grid gap-6 md:grid-cols-3 ${isAuthenticated ? (sortedPlans.length > 0 ? 'mt-5' : '') : 'mx-auto max-w-6xl'}`}>
                    {sortedPlans.map((plan) => {
                        const price = plan.prices.find((p) => p.interval === billingInterval);
                        const isCurrentPlan = userSubscription?.plan_id === plan.id;
                        const isHighlighted = plan.id === highlightedPlanId;
                        const isFreePlan = (price?.amount ?? 0) === 0;
                        const isContactPlan = plan.cta_type === 'contact';
                        const contactButtonLabel = plan.contact_button_text || 'Contact Sales';

                        return (
                            <Card
                                key={plan.id}
                                className={`relative flex flex-col rounded-2xl border transition-all ${
                                    isCurrentPlan
                                        ? 'ring-primary shadow-lg ring-2'
                                        : isHighlighted
                                          ? 'border-primary/40 from-primary/[0.04] bg-gradient-to-b to-transparent shadow-md'
                                          : 'hover:border-foreground/20 hover:-translate-y-0.5 hover:shadow-md'
                                }`}
                            >
                                {isHighlighted && !isCurrentPlan && (
                                    <Badge className="bg-primary text-primary-foreground absolute -top-3 right-4 rounded-full shadow-sm">
                                        Recommended
                                    </Badge>
                                )}
                                <CardHeader>
                                    <div className="mb-2 flex items-center justify-between">
                                        <CardTitle className="text-2xl">{plan.name}</CardTitle>
                                        {isCurrentPlan && <Badge className="bg-primary text-primary-foreground rounded-full">Current Plan</Badge>}
                                    </div>
                                    <CardDescription>{plan.description}</CardDescription>
                                </CardHeader>
                                <CardContent className="flex-grow">
                                    <div className="mb-6">
                                        {isContactPlan && !price ? (
                                            <>
                                                <div className="mb-2">
                                                    <span className="text-4xl font-bold tracking-tight">Custom</span>
                                                </div>
                                                <p className="text-sm font-medium text-amber-700">
                                                    Talk to our team for tailored pricing and onboarding.
                                                </p>
                                            </>
                                        ) : price ? (
                                            <>
                                                <div className="mb-2 flex items-end gap-2">
                                                    <span className="text-4xl font-bold tracking-tight">
                                                        {formatBillingPrice(price.amount, currency)}
                                                    </span>
                                                    <span className="text-muted-foreground mb-1 text-sm">
                                                        /{price.interval === 'monthly' ? 'month' : 'year'}
                                                    </span>
                                                </div>
                                                {price.interval === 'annually' && annualSavingPercent(plan.prices) !== null && (
                                                    <p className="text-sm font-medium text-emerald-700">
                                                        Save {annualSavingPercent(plan.prices)}% compared with paying monthly
                                                    </p>
                                                )}
                                                {price.trial_days > 0 && (
                                                    <p className="text-sm font-medium text-emerald-600">{price.trial_days} days free trial</p>
                                                )}
                                            </>
                                        ) : (
                                            <p className="text-muted-foreground text-sm">Price unavailable for this interval.</p>
                                        )}
                                    </div>

                                    <div className="mb-6">
                                        <h3 className="mb-4 text-sm font-semibold">Features included:</h3>
                                        <PlanFeatureList features={plan.features} />
                                    </div>

                                    {isContactPlan ? (
                                        <Button asChild className="w-full" variant={isHighlighted ? 'default' : 'secondary'}>
                                            <a href={plan.contact_url || '/contact'}>{contactButtonLabel}</a>
                                        </Button>
                                    ) : (
                                        <Button
                                            onClick={() => void handleSubscribe(plan)}
                                            disabled={isCurrentPlan || subscribingPlanId === plan.id || (!isFreePlan && !paymentsAvailable)}
                                            className="w-full"
                                            variant={isCurrentPlan ? 'outline' : isHighlighted ? 'default' : 'secondary'}
                                        >
                                            {isCurrentPlan
                                                ? 'Current Plan'
                                                : subscribingPlanId === plan.id
                                                  ? isFreePlan
                                                      ? 'Starting Free Plan...'
                                                      : 'Loading...'
                                                  : isFreePlan
                                                    ? 'Start Free'
                                                    : paymentsAvailable
                                                      ? 'Subscribe Now'
                                                      : 'Payments unavailable'}
                                        </Button>
                                    )}
                                </CardContent>
                            </Card>
                        );
                    })}
                </div>

                {subscribeError && (
                    <div className="mt-6 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-700">{subscribeError}</div>
                )}

                {content.faq_enabled &&
                    content.faq.length > 0 &&
                    (isAuthenticated ? (
                        <Panel icon={HelpCircle} tone="sky" title={content.faq_heading} className="mt-5" bodyClassName="p-0">
                            <div className="divide-y">
                                {content.faq.map((item, index) => (
                                    <details key={index} className="group px-5 py-4" open={index === 0}>
                                        <summary className="flex cursor-pointer list-none items-center justify-between gap-4 text-sm font-semibold [&::-webkit-details-marker]:hidden">
                                            {item.question}
                                            <ChevronDown
                                                className="text-muted-foreground size-4 shrink-0 transition-transform group-open:rotate-180"
                                                aria-hidden="true"
                                            />
                                        </summary>
                                        <p className="text-muted-foreground mt-2 text-sm whitespace-pre-line">{item.answer}</p>
                                    </details>
                                ))}
                            </div>
                        </Panel>
                    ) : (
                        <div className="bg-card mx-auto mt-16 max-w-4xl rounded-xl border p-8">
                            <h2 className="mb-4 text-2xl font-bold">{content.faq_heading}</h2>
                            <div className="space-y-6">
                                {content.faq.map((item, index) => (
                                    <div key={index}>
                                        <h3 className="mb-2 text-lg font-semibold">{item.question}</h3>
                                        <p className="text-muted-foreground whitespace-pre-line">{item.answer}</p>
                                    </div>
                                ))}
                            </div>
                        </div>
                    ))}
            </div>
        </div>
    );

    return (
        <>
            <Head title="Pricing" />
            {isAuthenticated ? (
                <AppLayout breadcrumbs={breadcrumbs} title={content.heading} description={content.intro ?? undefined}>
                    {pricingContent}
                </AppLayout>
            ) : (
                pricingContent
            )}
        </>
    );
}
