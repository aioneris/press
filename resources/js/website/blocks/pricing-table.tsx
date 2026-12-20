import { cn } from '@/lib/utils';
import { annualSavingPercent, formatBillingPrice } from '@/modules/billing/lib/format';
import type { BillingInterval, PricingPlan } from '@/types/website';
import { Check, Minus } from 'lucide-react';
import { useState } from 'react';
import { BlockShell } from '../block-shell';
import { FOCUS_RING, SmartLink } from '../links';
import { BlockIntro, itemHeadingTag } from './intro';
import type { BlockProps } from './types';

const INTERVAL_LABELS: Record<BillingInterval, { toggle: string; per: string }> = {
    monthly: { toggle: 'Monthly', per: '/month' },
    annually: { toggle: 'Yearly', per: '/year' },
};

const BUTTON = 'rounded-site-button mt-8 inline-flex min-h-11 w-full items-center justify-center px-5 py-2.5 text-sm font-semibold transition';

function Action({
    plan,
    interval,
    checkoutUrl,
    paymentsAvailable,
}: {
    plan: PricingPlan;
    interval: BillingInterval;
    checkoutUrl: string;
    paymentsAvailable: boolean;
}) {
    const style = plan.popular
        ? 'bg-site-primary text-site-primary-contrast shadow-sm hover:opacity-90'
        : 'border border-current/30 hover:bg-site-muted';

    if (plan.contact) {
        return plan.contact.url ? (
            <SmartLink href={plan.contact.url} className={cn(BUTTON, style, FOCUS_RING)}>
                {plan.contact.label}
            </SmartLink>
        ) : null;
    }

    const price = plan.prices[interval];

    if (!price) {
        return <p className="text-site-text-muted mt-8 text-center text-sm">Not available {INTERVAL_LABELS[interval].toggle.toLowerCase()}</p>;
    }

    if (price.amount > 0 && !paymentsAvailable) {
        return (
            <button type="button" disabled className={cn(BUTTON, 'border-site-border text-site-text-muted cursor-not-allowed border')}>
                Sign-ups opening soon
            </button>
        );
    }

    const params = new URLSearchParams({ plan_id: String(plan.id), interval });

    // Checkout lives in the member area, outside the public website.
    return (
        <a href={`${checkoutUrl}?${params}`} className={cn(BUTTON, style, FOCUS_RING)}>
            {price.amount === 0 ? 'Start for free' : `Choose ${plan.name}`}
        </a>
    );
}

export default function PricingTableBlock({ block, nested }: BlockProps<'pricing_table'>) {
    const { heading, intro, intervals, currency, payments_available, checkout_url, plans } = block.data;
    const Title = itemHeadingTag(heading);
    const [interval, setInterval] = useState<BillingInterval>(block.data.interval);
    const saving = Math.max(
        0,
        ...plans.map(
            (plan) => annualSavingPercent(Object.entries(plan.prices).map(([key, value]) => ({ interval: key, amount: value?.amount ?? 0 }))) ?? 0,
        ),
    );

    return (
        <BlockShell settings={block.settings} nested={nested}>
            <BlockIntro heading={heading} intro={intro} centered={block.settings.alignment === 'center'} />
            {intervals.length > 1 && (
                <div className="mb-10 flex justify-center">
                    <div role="group" aria-label="Billing period" className="bg-site-muted inline-flex rounded-full p-1">
                        {intervals.map((option) => (
                            <button
                                key={option}
                                type="button"
                                aria-pressed={interval === option}
                                onClick={() => setInterval(option)}
                                className={cn(
                                    'min-h-10 rounded-full px-5 text-sm font-semibold transition',
                                    interval === option ? 'bg-site-background text-site-text shadow-sm' : 'text-site-text-muted',
                                    FOCUS_RING,
                                )}
                            >
                                {INTERVAL_LABELS[option].toggle}
                                {option === 'annually' && saving > 0 && <span className="ml-1.5 text-xs font-semibold">Save up to {saving}%</span>}
                            </button>
                        ))}
                    </div>
                </div>
            )}
            <ul className={cn('grid items-stretch gap-6', plans.length === 2 ? 'mx-auto max-w-4xl md:grid-cols-2' : 'md:grid-cols-2 lg:grid-cols-3')}>
                {plans.map((plan) => {
                    const price = plan.prices[interval];

                    return (
                        <li key={plan.id} className={cn('site-card relative flex flex-col text-left', plan.popular && 'ring-site-primary ring-2')}>
                            {plan.popular && (
                                <p className="bg-site-primary text-site-primary-contrast absolute -top-3 left-6 rounded-full px-3 py-0.5 text-xs font-semibold">
                                    Recommended
                                </p>
                            )}
                            <Title className="font-site-heading text-xl font-semibold">{plan.name}</Title>
                            {plan.description && <p className="text-site-text-muted mt-2 text-sm leading-relaxed">{plan.description}</p>}
                            {!plan.contact && price && (
                                <p className="mt-6">
                                    <span className="font-site-heading text-4xl font-bold tracking-tight">
                                        {price.amount === 0 ? 'Free' : formatBillingPrice(price.amount, currency)}
                                    </span>
                                    {price.amount > 0 && <span className="text-site-text-muted ml-1 text-sm">{INTERVAL_LABELS[interval].per}</span>}
                                </p>
                            )}
                            {!plan.contact && price?.trial_days && (
                                <p className="text-site-primary mt-1 text-sm font-medium">{price.trial_days}-day free trial</p>
                            )}
                            {plan.features.length > 0 && (
                                <ul className="mt-6 space-y-3 text-sm">
                                    {plan.features.map((feature, index) => (
                                        <li key={index} className={cn('flex items-start gap-3', !feature.included && 'text-site-text-muted')}>
                                            {feature.included ? (
                                                <Check className="text-site-primary mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                            ) : (
                                                <Minus className="mt-0.5 size-4 shrink-0" aria-hidden="true" />
                                            )}
                                            <span>
                                                {!feature.included && <span className="sr-only">Not included: </span>}
                                                {feature.name}
                                                {feature.included && feature.value && <span className="ml-1.5 font-semibold">{feature.value}</span>}
                                            </span>
                                        </li>
                                    ))}
                                </ul>
                            )}
                            <div className="mt-auto">
                                <Action plan={plan} interval={interval} checkoutUrl={checkout_url} paymentsAvailable={payments_available} />
                            </div>
                        </li>
                    );
                })}
            </ul>
            {!payments_available && plans.some((plan) => !plan.contact && Object.values(plan.prices).some((price) => (price?.amount ?? 0) > 0)) && (
                <p className="text-site-text-muted mt-6 text-center text-sm">Online payments are not available yet.</p>
            )}
        </BlockShell>
    );
}
