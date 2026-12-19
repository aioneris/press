<?php

namespace App\Services\Billing;

use App\Models\BillingPayment;
use App\Models\CustomerSubscription;
use App\Models\PlanPrice;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;

/**
 * Subscriptions the member pays for one period at a time: bank transfer,
 * crypto, or a one-off card payment. Nothing is charged automatically and no
 * card is kept. Each confirmed payment starts the subscription or adds one
 * more period; unpaid ones end after the grace period (billing:renewals).
 *
 * Rows carry metadata.renewal = 'each_period' and metadata.provider of the
 * method used for the latest payment ('manual' or 'paystack').
 */
class PrepaidSubscriptions
{
    public const RENEWAL = 'each_period';

    /** Moving to a much cheaper plan adds at most this much time. */
    private const MAX_CONVERTED_DAYS = 5 * 365;

    public function __construct(private readonly PaymentGateways $gateways) {}

    /**
     * Start a subscription, or add a period to $renewing, for a payment.
     * Calling it again for a payment it already applied changes nothing.
     */
    public function apply(BillingPayment $payment, string $provider): CustomerSubscription
    {
        return DB::transaction(function () use ($payment, $provider): CustomerSubscription {
            User::query()->whereKey($payment->user_id)->lockForUpdate()->first();
            $payment = BillingPayment::query()->lockForUpdate()->findOrFail($payment->getKey());

            if ($payment->status === BillingPayment::CONFIRMED && $payment->subscription_id !== null) {
                return CustomerSubscription::query()->findOrFail($payment->subscription_id);
            }

            $price = PlanPrice::query()->findOrFail($payment->plan_price_id);
            $renewing = $payment->subscription_id !== null ? CustomerSubscription::query()->lockForUpdate()->find($payment->subscription_id) : null;

            $subscription = $renewing !== null && $this->canExtend($renewing)
                ? $this->extend($renewing, $price, $provider, $payment)
                : $this->start($payment, $price, $provider);

            $payment->forceFill(['subscription_id' => $subscription->getKey(), 'status' => BillingPayment::CONFIRMED])->save();

            return $subscription;
        });
    }

    public function cancel(CustomerSubscription $subscription, bool $immediately): void
    {
        $subscription->update($immediately ? [
            'current_subscription_key' => null,
            'status' => 'canceled',
            'canceled_at' => now(),
            'ended_at' => now(),
        ] : [
            'canceled_at' => now(),
            'metadata' => array_merge($subscription->metadata ?? [], ['cancel_at_period_end' => true]),
        ]);

        BillingPayment::query()->open()->where('subscription_id', $subscription->getKey())->update(['status' => BillingPayment::CANCELED]);
    }

    public function resume(CustomerSubscription $subscription): CustomerSubscription
    {
        if (! $this->canExtend($subscription)) {
            throw new InvalidArgumentException('This subscription has ended. Choose a plan to subscribe again.');
        }

        $subscription->update([
            'status' => 'active',
            'canceled_at' => null,
            'current_subscription_key' => CustomerSubscription::currentSubscriptionKeyFor($subscription->user_id),
            'metadata' => array_merge($subscription->metadata ?? [], ['cancel_at_period_end' => false]),
        ]);

        return $subscription->refresh();
    }

    /**
     * Still renewable: not ended, and inside the period or the grace days.
     */
    public function canExtend(CustomerSubscription $subscription): bool
    {
        $graceDays = app(ManualPaymentMethods::class)->graceDays();

        return $subscription->ended_at === null
            && $subscription->status !== 'canceled'
            && $subscription->current_period_end->copy()->addDays($graceDays)->isFuture();
    }

    private function extend(CustomerSubscription $subscription, PlanPrice $price, string $provider, BillingPayment $payment): CustomerSubscription
    {
        // The same plan gets one more period on the end. Another plan starts now,
        // and the time left is worth only what was paid for it: a year of the
        // cheapest plan must not become a year of the dearest.
        $changesPlan = (int) $subscription->plan_id !== (int) $price->plan_id;
        $from = ! $changesPlan && $subscription->current_period_end->isFuture() ? $subscription->current_period_end->copy() : now();
        $end = $this->periodEnd($from, $price);

        if ($changesPlan) {
            $end->addSeconds($this->convertedSeconds($subscription, $price, $payment));
        }

        $subscription->update([
            'plan_id' => $price->plan_id,
            'interval' => $price->interval,
            'amount' => $price->amount,
            'status' => 'active',
            'current_period_start' => $from,
            'current_period_end' => $end,
            'canceled_at' => null,
            'current_subscription_key' => CustomerSubscription::currentSubscriptionKeyFor($subscription->user_id),
            'metadata' => array_merge($subscription->metadata ?? [], [
                'provider' => $provider,
                'renewal' => self::RENEWAL,
                'cancel_at_period_end' => false,
                'last_payment' => $payment->reference,
                'reminded' => null,
            ]),
        ]);

        return $subscription->refresh();
    }

    /**
     * What the unused time of $subscription buys on another plan, in seconds.
     * Its value is counted at the lowest rate it can have been paid at, since
     * cheap annual and dearer monthly periods may have been stacked.
     */
    private function convertedSeconds(CustomerSubscription $subscription, PlanPrice $price, BillingPayment $payment): int
    {
        $left = (int) max(0, now()->diffInSeconds($subscription->current_period_end, false));
        $currency = data_get($subscription->metadata, 'currency');
        $newRate = $this->dailyRate((int) $price->amount, $price->interval);

        // Free plans cost nothing, and amounts in two currencies cannot be compared.
        if ($left === 0 || (int) $subscription->amount < 1 || $newRate <= 0 || (filled($currency) && $currency !== $payment->currency)) {
            return 0;
        }

        $paid = BillingPayment::query()
            ->where('subscription_id', $subscription->getKey())
            ->where('plan_id', $subscription->plan_id)
            ->where('status', BillingPayment::CONFIRMED)
            ->with('price')
            ->get()
            ->map(fn (BillingPayment $old): float => $this->dailyRate((int) $old->amount, (string) $old->price?->interval));

        $oldRate = $paid
            ->push($this->dailyRate((int) $subscription->amount, $subscription->interval))
            ->merge(PlanPrice::query()->where('plan_id', $subscription->plan_id)->where('is_active', true)->get()
                ->map(fn (PlanPrice $old): float => $this->dailyRate((int) $old->amount, $old->interval)))
            ->filter(fn (float $rate): bool => $rate > 0)
            ->min();

        return (int) min($left * $oldRate / $newRate, self::MAX_CONVERTED_DAYS * 86400);
    }

    private function dailyRate(int $amount, string $interval): float
    {
        return $amount / ($interval === 'annually' ? 365 : 365 / 12);
    }

    private function start(BillingPayment $payment, PlanPrice $price, string $provider): CustomerSubscription
    {
        // Whatever the member had (a free plan, an ended prepaid one) makes way.
        CustomerSubscription::query()
            ->where('user_id', $payment->user_id)
            ->whereNotNull('current_subscription_key')
            ->get()
            ->each(fn (CustomerSubscription $old) => $old->update([
                'current_subscription_key' => null,
                'status' => 'canceled',
                'canceled_at' => $old->canceled_at ?? now(),
                'ended_at' => now(),
            ]));

        $now = now();

        return CustomerSubscription::query()->create([
            'user_id' => $payment->user_id,
            'plan_id' => $price->plan_id,
            'current_subscription_key' => CustomerSubscription::currentSubscriptionKeyFor($payment->user_id),
            'stripe_subscription_id' => 'prepaid_'.$payment->reference,
            'stripe_customer_id' => 'prepaid_customer_'.$payment->user_id,
            'status' => 'active',
            'interval' => $price->interval,
            'amount' => $price->amount,
            'current_period_start' => $now,
            'current_period_end' => $this->periodEnd($now, $price),
            'metadata' => [
                'provider' => $provider,
                'renewal' => self::RENEWAL,
                'currency' => $payment->currency ?: $this->gateways->currency(),
                'last_payment' => $payment->reference,
            ],
        ]);
    }

    private function periodEnd(Carbon $from, PlanPrice $price): Carbon
    {
        return $price->interval === 'annually' ? $from->copy()->addYear() : $from->copy()->addMonth();
    }
}
