<?php

namespace App\Services\Billing\Paystack;

use App\Models\BillingPayment;
use App\Models\CustomerSubscription;
use App\Models\PlanPrice;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\WebhookLog;
use App\Services\Billing\ManualPaymentMethods;
use App\Services\Billing\PaymentGateways;
use App\Services\Billing\PrepaidSubscriptions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Subscriptions paid through Paystack.
 *
 * 1. initialize(): the member is sent to Paystack's hosted checkout for the
 *    Paystack plan matching the chosen price.
 * 2. complete(): on return, the transaction is verified and the local
 *    subscription is activated (charge.success does the same if the member
 *    never comes back).
 * 3. Webhooks keep renewals, failed payments and cancellations in sync.
 *
 * Local rows keep metadata.provider = 'paystack'; stripe_subscription_id and
 * stripe_customer_id hold Paystack's subscription and customer codes.
 */
class PaystackBilling
{
    public const PROVIDER = 'paystack';

    private const PENDING = 'paystack_pending_';

    public function __construct(
        private readonly PaystackClient $client,
        private readonly PaymentGateways $gateways,
    ) {}

    /**
     * Start checkout. Returns the Paystack payment page URL.
     */
    public function initialize(User $user, SubscriptionPlan $plan, PlanPrice $price, string $callbackUrl, ?CustomerSubscription $renewing = null): string
    {
        if (! $this->gateways->paystack()) {
            throw new InvalidArgumentException('Paystack payments are not available.');
        }

        if ((int) $price->amount < 1) {
            throw new InvalidArgumentException('Free plans do not need checkout.');
        }

        if ($renewing !== null) {
            if ($renewing->user_id !== $user->id || $renewing->renewsAutomatically() || ! app(PrepaidSubscriptions::class)->canExtend($renewing)) {
                throw new InvalidArgumentException('This subscription cannot be renewed this way.');
            }
        } else {
            $current = $this->current($user);

            if ($current !== null && data_get($current->metadata, 'provider') !== 'free') {
                throw new InvalidArgumentException('You already have a subscription. Cancel it first to choose another plan.');
            }
        }

        // Paying each period: a one-off charge, no Paystack plan, no saved card.
        $once = $renewing !== null || app(ManualPaymentMethods::class)->chargesEachPeriod();
        $reference = 'cps_'.Str::lower((string) Str::ulid());

        $transaction = $this->client->initializeTransaction(array_filter([
            'email' => $user->email,
            'amount' => (int) $price->amount,
            'currency' => $this->gateways->currency(),
            'plan' => $once ? null : $this->planCode($plan, $price),
            'reference' => $reference,
            'callback_url' => $callbackUrl,
            'metadata' => array_filter([
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'price_id' => $price->id,
                'interval' => $price->interval,
                'once' => $once ?: null,
                'renews' => $renewing?->getKey(),
                'signature' => $this->signature($reference, $user->id, $price->id, $once, $renewing?->getKey()),
            ]),
        ], fn ($value) => $value !== null));

        $url = $transaction['authorization_url'] ?? null;

        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            throw new RuntimeException('Paystack did not return a checkout page.');
        }

        return $url;
    }

    /**
     * Verify a returning member's payment and activate their subscription.
     */
    public function complete(User $user, string $reference): CustomerSubscription
    {
        $transaction = $this->client->verifyTransaction($reference);

        if ((int) data_get($transaction, 'metadata.user_id') !== $user->id) {
            throw new InvalidArgumentException('This payment belongs to another account.');
        }

        return $this->activate($transaction);
    }

    public function cancel(CustomerSubscription $subscription, bool $immediately): void
    {
        // Canceled before, to end with its period: Paystack has stopped it already.
        if (! data_get($subscription->metadata, 'cancel_at_period_end')) {
            $this->stopRenewal($subscription);
        }

        $subscription->update($immediately ? [
            'current_subscription_key' => null,
            'status' => 'canceled',
            'canceled_at' => now(),
            'ended_at' => now(),
        ] : [
            'canceled_at' => now(),
            'metadata' => array_merge($subscription->metadata ?? [], ['cancel_at_period_end' => true]),
        ]);
    }

    /**
     * End the subscription of an account that is being deleted. Unlike
     * cancel(), it asks Paystack what is running and fails when it gets no
     * answer, so that nobody is charged for an account they no longer have.
     */
    public function endForGood(CustomerSubscription $subscription): void
    {
        $remote = $this->remote($subscription);

        if ($remote !== null && in_array($remote['status'] ?? null, ['active', 'attention'], true)) {
            $this->client->disableSubscription((string) ($remote['subscription_code'] ?? ''), (string) ($remote['email_token'] ?? ''));
        }

        $subscription->update([
            'current_subscription_key' => null,
            'status' => 'canceled',
            'canceled_at' => $subscription->canceled_at ?? now(),
            'ended_at' => now(),
        ]);
    }

    /**
     * The subscription as Paystack has it, or null when it has none.
     *
     * @return array<string, mixed>|null
     */
    private function remote(CustomerSubscription $subscription): ?array
    {
        $code = $subscription->stripe_subscription_id;

        try {
            if (! str_starts_with($code, self::PENDING)) {
                return $this->client->subscription($code);
            }

            $plan = data_get($subscription->metadata, 'paystack_plan_code');

            return is_string($plan) ? ($this->client->subscriptions($subscription->stripe_customer_id, $plan)[0] ?? null) : null;
        } catch (RuntimeException $e) {
            if ($e->getCode() === 404) {
                return null;
            }

            throw $e;
        }
    }

    /**
     * Stop Paystack charging this subscription again.
     */
    public function stopRenewal(CustomerSubscription $subscription): void
    {
        [$code, $token] = $this->codes($subscription);

        if ($code !== null && $token !== null) {
            $this->client->disableSubscription($code, $token);
        }
    }

    public function resume(CustomerSubscription $subscription): CustomerSubscription
    {
        if ($subscription->ended_at !== null || $subscription->current_period_end->isPast()) {
            throw new InvalidArgumentException('This subscription has ended. Choose a plan to subscribe again.');
        }

        [$code, $token] = $this->codes($subscription);

        if ($code === null || $token === null) {
            throw new RuntimeException('The Paystack subscription could not be found.');
        }

        $this->client->enableSubscription($code, $token);

        $subscription->update([
            'status' => 'active',
            'canceled_at' => null,
            'current_subscription_key' => CustomerSubscription::currentSubscriptionKeyFor($subscription->user_id),
            'metadata' => array_merge($subscription->metadata ?? [], ['cancel_at_period_end' => false]),
        ]);

        return $subscription->refresh();
    }

    /**
     * Handle a verified webhook body. Returns false for a replayed event.
     *
     * @param  array<string, mixed>  $event
     */
    public function handleWebhook(array $event, string $rawPayload): bool
    {
        $type = (string) ($event['event'] ?? '');
        $data = is_array($event['data'] ?? null) ? $event['data'] : [];

        $log = WebhookLog::query()->firstOrCreate(
            ['stripe_event_id' => 'paystack_'.hash('sha256', $rawPayload)],
            ['provider' => self::PROVIDER, 'event_type' => 'paystack.'.$type, 'payload' => $event, 'processed' => false, 'attempts' => 0],
        );

        if ($log->processed) {
            return false;
        }

        try {
            match ($type) {
                'charge.success' => $this->onChargeSuccess($data),
                'subscription.create' => $this->onSubscriptionCreated($data),
                'invoice.update', 'invoice.create' => $this->onInvoice($data),
                'invoice.payment_failed' => $this->updateBySubscriptionCode($data, ['status' => 'past_due']),
                'subscription.not_renew' => $this->onNotRenewing($data),
                'subscription.disable' => $this->onDisabled($data),
                default => null,
            };

            $log->forceFill(['processed' => true, 'attempts' => $log->attempts + 1, 'last_attempted_at' => now(), 'error' => null])->save();
        } catch (\Throwable $e) {
            $log->forceFill(['attempts' => $log->attempts + 1, 'last_attempted_at' => now(), 'error' => Str::limit($e->getMessage(), 1000)])->save();

            throw $e;
        }

        return true;
    }

    /**
     * The Paystack plan for a price, created on first use and again whenever
     * the amount, currency or interval changes.
     */
    public function planCode(SubscriptionPlan $plan, PlanPrice $price): string
    {
        $currency = $this->gateways->currency();
        $signature = implode('|', [(int) $price->amount, $currency, $price->interval]);

        if ($price->paystack_plan_code && $price->paystack_plan_signature === $signature) {
            return (string) $price->paystack_plan_code;
        }

        $created = $this->client->createPlan([
            'name' => Str::limit($plan->name.' ('.$price->interval.')', 95, ''),
            'amount' => (int) $price->amount,
            'interval' => $price->interval === 'annually' ? 'annually' : 'monthly',
            'currency' => $currency,
            'description' => 'Created by '.config('app.name').' for plan #'.$plan->id,
        ]);

        $code = $created['plan_code'] ?? null;

        if (! is_string($code) || $code === '') {
            throw new RuntimeException('Paystack did not return a plan code.');
        }

        $price->forceFill(['paystack_plan_code' => $code, 'paystack_plan_signature' => $signature])->save();

        return $code;
    }

    /**
     * Create or refresh the local subscription from a successful transaction.
     *
     * @param  array<string, mixed>  $transaction
     */
    private function activate(array $transaction): CustomerSubscription
    {
        if (($transaction['status'] ?? null) !== 'success') {
            throw new InvalidArgumentException('The payment was not completed.');
        }

        // Anyone can start a transaction with the public key and write its
        // reference and metadata, so only ones made by initialize() count.
        if (! $this->startedHere($transaction)) {
            throw new InvalidArgumentException('This payment was not started on this website.');
        }

        $reference = (string) ($transaction['reference'] ?? '');
        $user = User::query()->findOrFail((int) data_get($transaction, 'metadata.user_id'));
        $price = PlanPrice::query()->with('plan')->findOrFail((int) data_get($transaction, 'metadata.price_id'));

        if ((int) ($transaction['amount'] ?? 0) < (int) $price->amount || strtoupper((string) ($transaction['currency'] ?? '')) !== $this->gateways->currency()) {
            throw new InvalidArgumentException('The amount paid does not match the plan.');
        }

        if (data_get($transaction, 'metadata.once')) {
            return $this->applyOneOff($transaction, $user, $price, $reference);
        }

        $customerCode = (string) data_get($transaction, 'customer.customer_code');
        $paidAt = Carbon::parse((string) ($transaction['paid_at'] ?? $transaction['paidAt'] ?? now()));
        $remote = $this->findRemoteSubscription($transaction);

        return DB::transaction(function () use ($user, $price, $reference, $customerCode, $paidAt, $remote): CustomerSubscription {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $existing = CustomerSubscription::query()
                ->where('user_id', $user->id)
                ->where('metadata->paystack_reference', $reference)
                ->first();

            if ($existing !== null) {
                return $existing;
            }

            // A free plan the member had is replaced by the paid one.
            CustomerSubscription::query()
                ->where('user_id', $user->id)
                ->whereNotNull('current_subscription_key')
                ->get()
                ->each(fn (CustomerSubscription $old) => $old->update([
                    'current_subscription_key' => null,
                    'status' => 'canceled',
                    'canceled_at' => now(),
                    'ended_at' => now(),
                    'metadata' => array_merge($old->metadata ?? [], ['replaced_by_paystack' => true]),
                ]));

            if ($customerCode !== '' && $user->paystack_customer_code !== $customerCode) {
                $user->forceFill(['paystack_customer_code' => $customerCode])->save();
            }

            $periodEnd = isset($remote['next_payment_date'])
                ? Carbon::parse((string) $remote['next_payment_date'])
                : ($price->interval === 'annually' ? $paidAt->copy()->addYear() : $paidAt->copy()->addMonth());

            return CustomerSubscription::query()->create([
                'user_id' => $user->id,
                'plan_id' => $price->plan_id,
                'current_subscription_key' => CustomerSubscription::currentSubscriptionKeyFor($user->id),
                'stripe_subscription_id' => $remote['subscription_code'] ?? self::PENDING.$reference,
                'stripe_customer_id' => $customerCode ?: 'paystack_customer_'.$user->id,
                'status' => 'active',
                'interval' => $price->interval,
                'amount' => $price->amount,
                'current_period_start' => $paidAt,
                'current_period_end' => $periodEnd,
                'trial_ends_at' => null,
                'canceled_at' => null,
                'ended_at' => null,
                'metadata' => array_filter([
                    'provider' => self::PROVIDER,
                    'currency' => $this->gateways->currency(),
                    'paystack_reference' => $reference,
                    'paystack_plan_code' => $price->paystack_plan_code,
                    'paystack_email_token' => $remote['email_token'] ?? null,
                ]),
            ]);
        });
    }

    /**
     * A one-off payment for one period: start or extend a prepaid subscription.
     *
     * @param  array<string, mixed>  $transaction
     */
    private function applyOneOff(array $transaction, User $user, PlanPrice $price, string $reference): CustomerSubscription
    {
        $renewing = data_get($transaction, 'metadata.renews');
        $renewing = $renewing !== null
            ? CustomerSubscription::query()->where('user_id', $user->id)->find((int) $renewing)
            : null;

        $payment = BillingPayment::query()->firstOrCreate(['reference' => $reference], [
            'user_id' => $user->id,
            'plan_id' => $price->plan_id,
            'plan_price_id' => $price->id,
            'subscription_id' => $renewing?->getKey(),
            'method' => self::PROVIDER,
            'amount' => (int) ($transaction['amount'] ?? $price->amount),
            'currency' => strtoupper((string) ($transaction['currency'] ?? $this->gateways->currency())),
            'status' => BillingPayment::SUBMITTED,
            'submitted_at' => now(),
        ]);

        if ($payment->method !== self::PROVIDER || (int) $payment->user_id !== $user->id || (int) $payment->plan_price_id !== $price->id) {
            throw new InvalidArgumentException('This payment reference belongs to another payment.');
        }

        return app(PrepaidSubscriptions::class)->apply($payment, self::PROVIDER);
    }

    /**
     * @param  array<string, mixed>  $transaction
     */
    private function startedHere(array $transaction): bool
    {
        $signature = data_get($transaction, 'metadata.signature');
        $renews = data_get($transaction, 'metadata.renews');

        return is_string($signature) && hash_equals($this->signature(
            (string) ($transaction['reference'] ?? ''),
            (int) data_get($transaction, 'metadata.user_id'),
            (int) data_get($transaction, 'metadata.price_id'),
            (bool) data_get($transaction, 'metadata.once'),
            $renews === null ? null : (int) $renews,
        ), $signature);
    }

    private function signature(string $reference, int $userId, int $priceId, bool $once, ?int $renews): string
    {
        return hash_hmac('sha256', implode('|', ['paystack-checkout', $reference, $userId, $priceId, $once ? 'once' : 'recurring', $renews ?? '']), (string) config('app.key'));
    }

    /**
     * @param  array<string, mixed>  $transaction
     * @return array<string, mixed>|null
     */
    private function findRemoteSubscription(array $transaction): ?array
    {
        $customerId = data_get($transaction, 'customer.id');
        $planId = data_get($transaction, 'plan_object.id') ?? data_get($transaction, 'plan.id');

        if ($customerId === null || $planId === null) {
            return null;
        }

        try {
            foreach ($this->client->subscriptions($customerId, $planId) as $subscription) {
                if (in_array($subscription['status'] ?? null, ['active', 'non-renewing', 'attention'], true)) {
                    return $subscription;
                }
            }
        } catch (\Throwable $e) {
            // The subscription may not exist yet; subscription.create fills it in.
            Log::info('Paystack subscription lookup failed', ['error' => $e->getMessage()]);
        }

        return null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function onChargeSuccess(array $data): void
    {
        // Automatic renewals are handled by the invoice events.
        if ($this->startedHere($data)) {
            $this->activate($data);
        } elseif (data_get($data, 'metadata.price_id')) {
            Log::warning('Ignored a Paystack payment that was not started on this website', ['reference' => $data['reference'] ?? null]);
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function onSubscriptionCreated(array $data): void
    {
        $code = (string) ($data['subscription_code'] ?? '');
        $customerCode = (string) data_get($data, 'customer.customer_code');

        if ($code === '' || CustomerSubscription::query()->where('stripe_subscription_id', $code)->exists()) {
            return;
        }

        $pending = CustomerSubscription::query()
            ->where('stripe_customer_id', $customerCode)
            ->where('stripe_subscription_id', 'like', self::PENDING.'%')
            ->latest('id')
            ->first();

        if ($pending === null) {
            return;
        }

        // Ended before Paystack had set it up, such as by deleting the account.
        if ($pending->ended_at !== null) {
            $this->client->disableSubscription($code, (string) ($data['email_token'] ?? ''));
        }

        $pending->update([
            'stripe_subscription_id' => $code,
            'current_period_end' => isset($data['next_payment_date']) ? Carbon::parse((string) $data['next_payment_date']) : $pending->current_period_end,
            'metadata' => array_merge($pending->metadata ?? [], ['paystack_email_token' => $data['email_token'] ?? null]),
        ]);
    }

    /**
     * A renewal invoice: paid ones extend the period, unpaid ones flag it.
     *
     * @param  array<string, mixed>  $data
     */
    private function onInvoice(array $data): void
    {
        $paid = (bool) ($data['paid'] ?? false) || ($data['status'] ?? null) === 'success';
        $next = data_get($data, 'subscription.next_payment_date');

        $this->updateBySubscriptionCode($data, $paid ? array_filter([
            'status' => 'active',
            'current_period_start' => now(),
            'current_period_end' => $next ? Carbon::parse((string) $next) : null,
        ]) : ['status' => 'past_due']);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function onNotRenewing(array $data): void
    {
        $subscription = $this->bySubscriptionCode($data);

        $subscription?->update([
            'canceled_at' => $subscription->canceled_at ?? now(),
            'metadata' => array_merge($subscription->metadata ?? [], ['cancel_at_period_end' => true]),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function onDisabled(array $data): void
    {
        $this->updateBySubscriptionCode($data, [
            'status' => 'canceled',
            'current_subscription_key' => null,
            'ended_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $attributes
     */
    private function updateBySubscriptionCode(array $data, array $attributes): void
    {
        $this->bySubscriptionCode($data)?->update($attributes);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function bySubscriptionCode(array $data): ?CustomerSubscription
    {
        $code = $data['subscription_code'] ?? data_get($data, 'subscription.subscription_code');

        if (! is_string($code) || $code === '') {
            return null;
        }

        return CustomerSubscription::query()
            ->where('stripe_subscription_id', $code)
            ->where('metadata->provider', self::PROVIDER)
            ->first();
    }

    /**
     * Subscription code and email token, looked up from Paystack if the
     * subscription.create webhook has not arrived yet.
     *
     * @return array{0: string|null, 1: string|null}
     */
    private function codes(CustomerSubscription $subscription): array
    {
        $code = $subscription->stripe_subscription_id;
        $token = data_get($subscription->metadata, 'paystack_email_token');

        if (str_starts_with($code, self::PENDING) || ! is_string($token)) {
            $user = User::query()->find($subscription->user_id);
            $planCode = data_get($subscription->metadata, 'paystack_plan_code');

            if ($user?->paystack_customer_code && is_string($planCode)) {
                try {
                    $plan = $this->client->subscriptions($user->paystack_customer_code, $planCode)[0] ?? null;
                    $code = is_string($plan['subscription_code'] ?? null) ? $plan['subscription_code'] : $code;
                    $token = is_string($plan['email_token'] ?? null) ? $plan['email_token'] : $token;
                } catch (\Throwable) {
                    // Fall through: nothing to disable on Paystack yet.
                }
            }
        }

        return [str_starts_with($code, self::PENDING) ? null : $code, is_string($token) ? $token : null];
    }

    private function current(User $user): ?CustomerSubscription
    {
        return CustomerSubscription::query()
            ->where('user_id', $user->id)
            ->whereIn('status', CustomerSubscription::CURRENT_SLOT_STATUSES)
            ->whereNull('ended_at')
            ->latest('id')
            ->first();
    }
}
