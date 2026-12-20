<?php

namespace App\Services\Billing;

use App\Models\CustomerSubscription;
use App\Models\PlanPrice;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Billing\Concerns\HasStripeClient;
use App\Services\Billing\Paystack\PaystackBilling;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;

/**
 * Manages local and Stripe-backed subscription lifecycle operations.
 */
class SubscriptionService
{
    use HasStripeClient;

    private const FREE_PLAN_PERIOD_YEARS = 100;

    public function subscribe(
        User $user,
        SubscriptionPlan $plan,
        string $interval = 'monthly',
        ?string $paymentMethod = null
    ): array {
        $this->ensurePlanIsActive($plan);

        $price = $plan->prices()
            ->where('interval', $interval)
            ->where('is_active', true)
            ->firstOrFail();

        if ((int) $price->amount === 0) {
            return $this->subscribeToFreePlan($user, $plan, $interval);
        }

        $stripeCustomerId = $this->getOrCreateStripeCustomer($user);
        $stripePriceId = $this->getOrCreateStripePrice($plan, $price);

        if ($paymentMethod) {
            try {
                $this->getStripeClient()->paymentMethods->attach($paymentMethod, [
                    'customer' => $stripeCustomerId,
                ]);
            } catch (ApiErrorException $e) {
                if (! str_contains(strtolower($e->getMessage()), 'already')) {
                    throw $e;
                }
            }

            $this->getStripeClient()->customers->update($stripeCustomerId, [
                'invoice_settings' => [
                    'default_payment_method' => $paymentMethod,
                ],
            ]);
        }

        $payload = [
            'customer' => $stripeCustomerId,
            'items' => [
                [
                    'price' => $stripePriceId,
                    'quantity' => 1,
                ],
            ],
            'collection_method' => 'charge_automatically',
            'payment_behavior' => 'default_incomplete',
            'payment_settings' => [
                'save_default_payment_method' => 'on_subscription',
            ],
            'expand' => ['latest_invoice.payment_intent'],
        ];

        if ($paymentMethod) {
            $payload['default_payment_method'] = $paymentMethod;
        }

        if (($trialDays = $this->trialDays((int) $user->id, $price)) > 0) {
            $payload['trial_period_days'] = $trialDays;
        }

        $subscription = $this->getStripeClient()->subscriptions->create($payload);

        try {
            $localSubscription = DB::transaction(
                fn () => $this->syncSubscriptionToDB($user, $plan, $subscription, $interval)
            );

            $paymentIntent = data_get($subscription, 'latest_invoice.payment_intent');

            return [
                'subscription' => $localSubscription,
                'payment_intent_client_secret' => data_get($paymentIntent, 'client_secret'),
                'payment_intent_status' => data_get($paymentIntent, 'status'),
                'requires_action' => in_array(
                    data_get($paymentIntent, 'status'),
                    ['requires_action', 'requires_confirmation'],
                    true
                ),
            ];
        } catch (\Throwable $e) {
            try {
                $this->getStripeClient()->subscriptions->cancel($subscription->id, [
                    'invoice_now' => false,
                    'prorate' => false,
                ]);
            } catch (\Throwable $rollbackException) {
                Log::error('Failed to rollback Stripe subscription after local persistence error', [
                    'user_id' => $user->id,
                    'stripe_subscription_id' => $subscription->id,
                    'error' => $rollbackException->getMessage(),
                ]);
            }

            throw $e;
        }
    }

    public function subscribeToFreePlan(
        User $user,
        SubscriptionPlan $plan,
        string $interval = 'monthly'
    ): array {
        $this->ensurePlanIsActive($plan);

        $price = $plan->prices()
            ->where('interval', $interval)
            ->where('is_active', true)
            ->firstOrFail();

        if ((int) $price->amount !== 0) {
            throw new \InvalidArgumentException('Selected plan price is not a free tier.');
        }

        $subscription = DB::transaction(function () use ($user, $plan, $interval, $price) {
            $lockedUser = User::query()
                ->whereKey($user->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $current = $this->normalizeCurrentSubscriptions($lockedUser);

            if ($current instanceof CustomerSubscription) {
                return $this->replaceWithFreePlan($current, $plan, $interval, $price);
            }

            $now = now();
            $periodEnd = $now->copy()->addYears(self::FREE_PLAN_PERIOD_YEARS);

            return CustomerSubscription::create([
                'user_id' => $lockedUser->id,
                'plan_id' => $plan->id,
                'current_subscription_key' => $this->currentSubscriptionKeyFor($lockedUser->id),
                'stripe_subscription_id' => 'sub_free_'.$lockedUser->id.'_'.str()->uuid(),
                'stripe_customer_id' => $lockedUser->stripe_id ?: 'cus_free_'.$lockedUser->id,
                'status' => 'active',
                'interval' => $interval,
                'amount' => 0,
                'current_period_start' => $now,
                'current_period_end' => $periodEnd,
                'trial_ends_at' => null,
                'canceled_at' => null,
                'ended_at' => null,
                'metadata' => [
                    'provider' => 'free',
                    'currency' => config('services.stripe.currency', 'USD'),
                    'free_tier' => true,
                ],
            ]);
        });

        return [
            'subscription' => $subscription->refresh(),
            'payment_intent_client_secret' => null,
            'payment_intent_status' => null,
            'requires_action' => false,
        ];
    }

    public function swapPlan(
        CustomerSubscription $subscription,
        SubscriptionPlan $newPlan,
        string $interval = 'monthly',
        bool $prorateCosts = true
    ): CustomerSubscription {
        $this->ensurePlanIsActive($newPlan);

        if (! $subscription->renewsAutomatically()) {
            throw new \InvalidArgumentException('Subscriptions paid each period change plan when you renew. Choose the new plan on the renewal page.');
        }

        $newPrice = $newPlan->prices()
            ->where('interval', $interval)
            ->where('is_active', true)
            ->firstOrFail();

        if ((int) $newPrice->amount === 0) {
            return $this->replaceWithFreePlan($subscription, $newPlan, $interval, $newPrice);
        }

        $provider = data_get($subscription->metadata, 'provider');

        if ($provider === 'free') {
            throw new \InvalidArgumentException('Upgrading from a free plan requires checkout so a payment method can be collected.');
        }

        if ($provider === PaystackBilling::PROVIDER) {
            throw new \InvalidArgumentException('Paystack subscriptions cannot change plan. Cancel this subscription, then subscribe to the new plan.');
        }

        if ($provider === 'local') {
            return DB::transaction(function () use ($subscription, $newPlan, $interval, $newPrice) {
                $subscription->update([
                    'plan_id' => $newPlan->id,
                    'interval' => $interval,
                    'amount' => $newPrice->amount,
                    'current_subscription_key' => CustomerSubscription::resolveCurrentSubscriptionKey(
                        $subscription->user_id,
                        $subscription->status,
                        $subscription->ended_at,
                    ),
                ]);

                return $subscription->refresh();
            });
        }

        $stripePriceId = $this->getOrCreateStripePrice($newPlan, $newPrice);
        $stripeSubscription = $this->getStripeClient()->subscriptions->retrieve(
            $subscription->stripe_subscription_id
        );
        $stripeItemId = data_get($stripeSubscription, 'items.data.0.id');

        if (! $stripeItemId) {
            throw new \RuntimeException('Unable to determine current Stripe subscription item.');
        }

        $updatedStripeSubscription = $this->getStripeClient()->subscriptions->update(
            $subscription->stripe_subscription_id,
            [
                'items' => [
                    [
                        'id' => $stripeItemId,
                        'price' => $stripePriceId,
                    ],
                ],
                'proration_behavior' => $prorateCosts ? 'always_invoice' : 'none',
                // The difference is paid now, or the plan does not change: otherwise
                // a year of a dearer plan could be used before its first invoice.
                ...($prorateCosts ? ['payment_behavior' => 'error_if_incomplete'] : []),
                'expand' => ['latest_invoice.payment_intent'],
            ]
        );

        return DB::transaction(function () use ($subscription, $newPlan, $interval, $updatedStripeSubscription) {
            $subscription->update(array_merge(
                ['plan_id' => $newPlan->id],
                $this->mapStripeSubscription($updatedStripeSubscription, $newPlan, $interval)
            ));

            return $subscription->refresh();
        });
    }

    public function cancel(CustomerSubscription $subscription, bool $immediately = false): void
    {
        $provider = data_get($subscription->metadata, 'provider');

        if (! $subscription->renewsAutomatically()) {
            app(PrepaidSubscriptions::class)->cancel($subscription, $immediately);

            return;
        }

        if ($provider === PaystackBilling::PROVIDER) {
            app(PaystackBilling::class)->cancel($subscription, $immediately);

            return;
        }

        if (in_array($provider, ['free', 'local'], true)) {
            DB::transaction(function () use ($subscription, $immediately) {
                $endedAt = $immediately ? now() : $subscription->current_period_end;

                $subscription->update([
                    'current_subscription_key' => null,
                    'status' => 'canceled',
                    'canceled_at' => now(),
                    'ended_at' => $endedAt ?: now(),
                ]);
            });

            return;
        }

        if ($immediately) {
            $stripeSubscription = $this->getStripeClient()->subscriptions->cancel($subscription->stripe_subscription_id, [
                'invoice_now' => false,
            ]);

            DB::transaction(function () use ($subscription, $stripeSubscription) {
                $subscription->update([
                    'current_subscription_key' => null,
                    'status' => 'canceled',
                    'canceled_at' => now(),
                    'ended_at' => $stripeSubscription->ended_at
                        ? Carbon::createFromTimestamp((int) $stripeSubscription->ended_at)
                        : now(),
                ]);
            });

            return;
        }

        $this->getStripeClient()->subscriptions->update($subscription->stripe_subscription_id, [
            'cancel_at_period_end' => true,
        ]);

        DB::transaction(function () use ($subscription) {
            $subscription->update([
                'canceled_at' => now(),
                'current_subscription_key' => $this->currentSubscriptionKeyFor($subscription->user_id),
                'metadata' => array_merge($subscription->metadata ?? [], [
                    'cancel_at_period_end' => true,
                ]),
            ]);
        });
    }

    /**
     * End every plan of an account that is about to be deleted, straight
     * away. Afterwards nothing is left here to cancel a plan with, so when a
     * provider cannot confirm it the account has to stay.
     *
     * @throws PlanNotEnded
     */
    public function endAllFor(User $user): void
    {
        $running = CustomerSubscription::query()->where('user_id', $user->getKey())->whereNull('ended_at')->get();

        foreach ($running as $subscription) {
            try {
                $this->endForGood($subscription);
            } catch (\Throwable $e) {
                report($e);

                throw PlanNotEnded::because($e);
            }
        }
    }

    private function endForGood(CustomerSubscription $subscription): void
    {
        if ($subscription->renewsAutomatically() && data_get($subscription->metadata, 'provider') === PaystackBilling::PROVIDER) {
            app(PaystackBilling::class)->endForGood($subscription);

            return;
        }

        try {
            $this->cancel($subscription, immediately: true);
        } catch (InvalidRequestException $e) {
            // Stripe answers this for one that has ended already: nothing is charged.
            if ($e->getStripeCode() !== 'resource_missing') {
                throw $e;
            }

            $subscription->update([
                'current_subscription_key' => null,
                'status' => 'canceled',
                'canceled_at' => $subscription->canceled_at ?? now(),
                'ended_at' => now(),
            ]);
        }
    }

    public function resume(CustomerSubscription $subscription): CustomerSubscription
    {
        $provider = data_get($subscription->metadata, 'provider');

        if (! $subscription->renewsAutomatically()) {
            return app(PrepaidSubscriptions::class)->resume($subscription);
        }

        if ($provider === PaystackBilling::PROVIDER) {
            return app(PaystackBilling::class)->resume($subscription);
        }

        if (in_array($provider, ['free', 'local'], true)) {
            return DB::transaction(function () use ($subscription) {
                $subscription->update([
                    'current_subscription_key' => $this->currentSubscriptionKeyFor($subscription->user_id),
                    'status' => 'active',
                    'canceled_at' => null,
                    'ended_at' => null,
                ]);

                return $subscription->refresh();
            });
        }

        $this->getStripeClient()->subscriptions->update($subscription->stripe_subscription_id, [
            'cancel_at_period_end' => false,
        ]);

        return DB::transaction(function () use ($subscription) {
            $subscription->update([
                'current_subscription_key' => $this->currentSubscriptionKeyFor($subscription->user_id),
                'status' => 'active',
                'canceled_at' => null,
                'metadata' => array_merge($subscription->metadata ?? [], [
                    'cancel_at_period_end' => false,
                ]),
            ]);

            return $subscription->refresh();
        });
    }

    public function changeBillingCycle(
        CustomerSubscription $subscription,
        string $newInterval
    ): CustomerSubscription {
        $currentPlan = $subscription->plan;
        $newPrice = $currentPlan->prices()
            ->where('interval', $newInterval)
            ->where('is_active', true)
            ->firstOrFail();

        return $this->swapPlan($subscription, $currentPlan, $newInterval);
    }

    public function getStripeSubscription(CustomerSubscription $subscription)
    {
        return $this->getStripeClient()->subscriptions->retrieve($subscription->stripe_subscription_id, [
            'expand' => ['customer', 'latest_invoice.payment_intent'],
        ]);
    }

    public function getStripeInvoices(CustomerSubscription $subscription, int $limit = 24): array
    {
        $invoices = $this->getStripeClient()->invoices->all([
            'customer' => $subscription->stripe_customer_id,
            'subscription' => $subscription->stripe_subscription_id,
            'limit' => $limit,
        ]);

        return $invoices->data ?? [];
    }

    public function getUpcomingStripeInvoice(CustomerSubscription $subscription): ?object
    {
        try {
            return $this->getStripeClient()->invoices->upcoming([
                'customer' => $subscription->stripe_customer_id,
                'subscription' => $subscription->stripe_subscription_id,
            ]);
        } catch (\Throwable $e) {
            return null;
        }
    }

    public function getOrCreateStripeCustomer(User $user): string
    {
        if ($user->stripe_id) {
            return $user->stripe_id;
        }

        $customer = $this->getStripeClient()->customers->create([
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone,
            'metadata' => [
                'user_id' => (string) $user->id,
            ],
        ]);

        // forceFill: stripe_id is intentionally excluded from User::$fillable
        // so it can never be mass-assigned from request input.
        $user->forceFill(['stripe_id' => $customer->id])->save();

        return $customer->id;
    }

    public function normalizeCurrentSubscriptions(User $user): ?CustomerSubscription
    {
        return DB::transaction(function () use ($user) {
            $currentSubscriptions = $user->subscriptions()
                ->whereIn('status', CustomerSubscription::CURRENT_SLOT_STATUSES)
                ->whereNull('ended_at')
                ->orderByDesc('created_at')
                ->lockForUpdate()
                ->get();

            $current = $currentSubscriptions->first();

            if (! $current) {
                return null;
            }

            $duplicates = $currentSubscriptions->slice(1);
            $stripeDuplicates = [];

            foreach ($duplicates as $duplicate) {
                $provider = data_get($duplicate->metadata, 'provider');

                if ($provider === 'stripe' && ! empty($duplicate->stripe_subscription_id)) {
                    $stripeDuplicates[] = [
                        'subscription_id' => $duplicate->id,
                        'stripe_subscription_id' => $duplicate->stripe_subscription_id,
                    ];
                }

                $duplicate->update([
                    'current_subscription_key' => null,
                    'status' => 'canceled',
                    'canceled_at' => now(),
                    'ended_at' => now(),
                    'metadata' => array_merge($duplicate->metadata ?? [], [
                        'normalized_duplicate' => true,
                    ]),
                ]);
            }

            if ($stripeDuplicates !== []) {
                DB::afterCommit(function () use ($user, $stripeDuplicates): void {
                    foreach ($stripeDuplicates as $duplicate) {
                        try {
                            $this->getStripeClient()->subscriptions->cancel($duplicate['stripe_subscription_id'], [
                                'invoice_now' => false,
                                'prorate' => false,
                            ]);
                        } catch (\Throwable $e) {
                            Log::warning('Failed to cancel duplicate Stripe subscription during normalization', [
                                'user_id' => $user->id,
                                'subscription_id' => $duplicate['subscription_id'],
                                'stripe_subscription_id' => $duplicate['stripe_subscription_id'],
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                });
            }

            return $current->refresh();
        });
    }

    public function getCurrentSubscriptionForDisplay(User $user): ?CustomerSubscription
    {
        return $user->subscriptions()
            ->whereIn('status', CustomerSubscription::CURRENT_SLOT_STATUSES)
            ->whereNull('ended_at')
            ->orderByDesc('created_at')
            ->first();
    }

    public function currentSubscriptionKeyFor(int $userId): string
    {
        return CustomerSubscription::currentSubscriptionKeyFor($userId);
    }

    public function replaceFreeSubscriptionWithPaidPlan(
        CustomerSubscription $subscription,
        SubscriptionPlan $plan,
        string $interval,
        string $paymentMethod
    ): array {
        $this->ensurePlanIsActive($plan);

        if (data_get($subscription->metadata, 'provider') !== 'free') {
            throw new \InvalidArgumentException('This subscription is not a free tier subscription.');
        }

        $price = $plan->prices()
            ->where('interval', $interval)
            ->where('is_active', true)
            ->firstOrFail();

        if ((int) $price->amount < 1) {
            throw new \InvalidArgumentException('Upgrade target must be a paid plan.');
        }

        $stripeCustomerId = $this->getOrCreateStripeCustomer($subscription->user);
        $stripePriceId = $this->getOrCreateStripePrice($plan, $price);

        try {
            $this->getStripeClient()->paymentMethods->attach($paymentMethod, [
                'customer' => $stripeCustomerId,
            ]);
        } catch (ApiErrorException $e) {
            if (! str_contains(strtolower($e->getMessage()), 'already')) {
                throw $e;
            }
        }

        $this->getStripeClient()->customers->update($stripeCustomerId, [
            'invoice_settings' => [
                'default_payment_method' => $paymentMethod,
            ],
        ]);

        $payload = [
            'customer' => $stripeCustomerId,
            'items' => [
                [
                    'price' => $stripePriceId,
                    'quantity' => 1,
                ],
            ],
            'collection_method' => 'charge_automatically',
            'payment_behavior' => 'default_incomplete',
            'payment_settings' => [
                'save_default_payment_method' => 'on_subscription',
            ],
            'default_payment_method' => $paymentMethod,
            'expand' => ['latest_invoice.payment_intent'],
        ];

        if (($trialDays = $this->trialDays((int) $subscription->user_id, $price)) > 0) {
            $payload['trial_period_days'] = $trialDays;
        }

        $stripeSubscription = $this->getStripeClient()->subscriptions->create($payload);

        try {
            $localSubscription = DB::transaction(function () use ($subscription, $plan, $interval, $stripeSubscription) {
                $subscription->update([
                    'current_subscription_key' => null,
                    'status' => 'canceled',
                    'canceled_at' => now(),
                    'ended_at' => now(),
                    'metadata' => array_merge($subscription->metadata ?? [], [
                        'upgraded_to_paid' => true,
                    ]),
                ]);

                return $this->syncSubscriptionToDB($subscription->user, $plan, $stripeSubscription, $interval);
            });

            $paymentIntent = data_get($stripeSubscription, 'latest_invoice.payment_intent');

            return [
                'subscription' => $localSubscription,
                'payment_intent_client_secret' => data_get($paymentIntent, 'client_secret'),
                'payment_intent_status' => data_get($paymentIntent, 'status'),
                'requires_action' => in_array(
                    data_get($paymentIntent, 'status'),
                    ['requires_action', 'requires_confirmation'],
                    true
                ),
            ];
        } catch (\Throwable $e) {
            try {
                $this->getStripeClient()->subscriptions->cancel($stripeSubscription->id, [
                    'invoice_now' => false,
                    'prorate' => false,
                ]);
            } catch (\Throwable $rollbackException) {
                Log::error('Failed to rollback Stripe subscription after free-tier upgrade error', [
                    'user_id' => $subscription->user_id,
                    'stripe_subscription_id' => $stripeSubscription->id,
                    'error' => $rollbackException->getMessage(),
                ]);
            }

            throw $e;
        }
    }

    /** One free trial per member, on whichever plan they take it. */
    private function trialDays(int $userId, PlanPrice $price): int
    {
        $had = CustomerSubscription::query()
            ->where('user_id', $userId)
            ->where(fn ($query) => $query->whereNotNull('trial_ends_at')->orWhere('metadata->had_trial', true))
            ->exists();

        return $had ? 0 : max(0, (int) $price->trial_days);
    }

    private function syncSubscriptionToDB(
        User $user,
        SubscriptionPlan $plan,
        $stripeSubscription,
        string $interval
    ): CustomerSubscription {
        $existingSubscription = CustomerSubscription::where(
            'stripe_subscription_id',
            $stripeSubscription->id
        )->first();

        if ($existingSubscription) {
            $existingSubscription->update(array_merge(
                [
                    'current_subscription_key' => CustomerSubscription::resolveCurrentSubscriptionKey(
                        $user->id,
                        $stripeSubscription->status,
                        data_get($stripeSubscription, 'ended_at'),
                    ),
                ],
                $this->mapStripeSubscription($stripeSubscription, $plan, $interval)
            ));

            return $existingSubscription;
        }

        return CustomerSubscription::updateOrCreate(
            [
                'stripe_subscription_id' => $stripeSubscription->id,
            ],
            array_merge(
                [
                    'user_id' => $user->id,
                    'plan_id' => $plan->id,
                    'current_subscription_key' => CustomerSubscription::resolveCurrentSubscriptionKey(
                        $user->id,
                        $stripeSubscription->status,
                        data_get($stripeSubscription, 'ended_at'),
                    ),
                ],
                $this->mapStripeSubscription($stripeSubscription, $plan, $interval)
            )
        );
    }

    private function mapStripeSubscription($stripeSubscription, SubscriptionPlan $plan, string $interval): array
    {
        $price = $plan->prices()
            ->where('interval', $interval)
            ->first();

        return [
            'stripe_subscription_id' => $stripeSubscription->id,
            'stripe_customer_id' => $stripeSubscription->customer,
            'status' => $stripeSubscription->status,
            'interval' => $interval,
            'amount' => $price->amount,
            'current_period_start' => Carbon::createFromTimestamp((int) $stripeSubscription->current_period_start),
            'current_period_end' => Carbon::createFromTimestamp((int) $stripeSubscription->current_period_end),
            'trial_ends_at' => $stripeSubscription->trial_end
                ? Carbon::createFromTimestamp((int) $stripeSubscription->trial_end)
                : null,
            'metadata' => [
                'provider' => 'stripe',
                'currency' => config('services.stripe.currency', 'USD'),
                'cancel_at_period_end' => (bool) ($stripeSubscription->cancel_at_period_end ?? false),
            ],
        ];
    }

    private function getOrCreateStripePrice(SubscriptionPlan $plan, PlanPrice $price): string
    {
        if ($price->stripe_price_id) {
            return $price->stripe_price_id;
        }

        $productId = $this->getOrCreateStripeProduct($plan);
        $rawAmount = $price->getRawOriginal('amount');

        if (is_numeric($rawAmount) && floor((float) $rawAmount) !== (float) $rawAmount) {
            throw new \InvalidArgumentException(
                'Plan price amount must be stored in minor currency units before creating a Stripe price.'
            );
        }

        $unitAmount = (int) $price->amount;

        if ($unitAmount < 1) {
            throw new \InvalidArgumentException('Free plans should not create Stripe prices.');
        }

        $stripePrice = $this->getStripeClient()->prices->create([
            'product' => $productId,
            'unit_amount' => $unitAmount,
            'currency' => strtolower((string) config('services.stripe.currency', 'USD')),
            'recurring' => [
                'interval' => $price->interval === 'annually' ? 'year' : 'month',
            ],
            'metadata' => [
                'plan_id' => (string) $plan->id,
                'plan_slug' => $plan->slug,
                'interval' => $price->interval,
            ],
        ]);

        $price->update([
            'stripe_price_id' => $stripePrice->id,
        ]);

        return $stripePrice->id;
    }

    private function getOrCreateStripeProduct(SubscriptionPlan $plan): string
    {
        if ($plan->stripe_product_id) {
            return $plan->stripe_product_id;
        }

        $stripeProduct = $this->getStripeClient()->products->create([
            'name' => $plan->name,
            'description' => $plan->description,
            'metadata' => [
                'plan_id' => (string) $plan->id,
                'plan_slug' => $plan->slug,
            ],
        ]);

        $plan->update([
            'stripe_product_id' => $stripeProduct->id,
        ]);

        return $stripeProduct->id;
    }

    private function replaceWithFreePlan(
        CustomerSubscription $subscription,
        SubscriptionPlan $plan,
        string $interval,
        PlanPrice $price
    ): CustomerSubscription {
        $provider = data_get($subscription->metadata, 'provider');

        if ($provider === 'stripe' && ! empty($subscription->stripe_subscription_id)) {
            $this->getStripeClient()->subscriptions->cancel($subscription->stripe_subscription_id, [
                'invoice_now' => false,
                'prorate' => false,
            ]);
        }

        if ($provider === PaystackBilling::PROVIDER) {
            app(PaystackBilling::class)->stopRenewal($subscription);
        }

        $now = now();
        $periodEnd = $now->copy()->addYears(self::FREE_PLAN_PERIOD_YEARS);

        return DB::transaction(function () use ($subscription, $plan, $interval, $price, $now, $periodEnd) {
            $subscription->update([
                'plan_id' => $plan->id,
                'current_subscription_key' => $this->currentSubscriptionKeyFor($subscription->user_id),
                'stripe_subscription_id' => 'sub_free_'.$subscription->user_id.'_'.str()->uuid(),
                'stripe_customer_id' => $subscription->stripe_customer_id ?: ($subscription->user->stripe_id ?: 'cus_free_'.$subscription->user_id),
                'status' => 'active',
                'interval' => $interval,
                'amount' => $price->amount,
                'current_period_start' => $now,
                'current_period_end' => $periodEnd,
                'trial_ends_at' => null,
                'canceled_at' => null,
                'ended_at' => null,
                'metadata' => array_filter([
                    'provider' => 'free',
                    'currency' => config('services.stripe.currency', 'USD'),
                    'free_tier' => true,
                    // So the old payment cannot start the paid plan again, nor a second trial begin.
                    'paystack_reference' => data_get($subscription->metadata, 'paystack_reference'),
                    'had_trial' => $subscription->trial_ends_at !== null || data_get($subscription->metadata, 'had_trial') ? true : null,
                ]),
            ]);

            return $subscription->refresh();
        });
    }

    private function ensurePlanIsActive(SubscriptionPlan $plan): void
    {
        if (! $plan->is_active) {
            throw new \InvalidArgumentException('Selected plan is not active.');
        }
    }
}
