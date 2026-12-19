<?php

namespace App\Services\Billing;

use App\Models\BillingPayment;
use App\Models\CustomerSubscription;
use App\Models\PlanPrice;
use App\Models\User;
use App\Notifications\BillingNotice;
use App\Services\Audit\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

/**
 * Bank transfer and crypto payments.
 *
 * 1. create(): the member picks a plan and a method and gets the account
 *    or wallet details with a reference to quote.
 * 2. markSent(): they say they have paid (with their transaction id).
 * 3. confirm() / reject(): an admin checks the money arrived. Confirming
 *    starts the subscription or adds a period (PrepaidSubscriptions).
 *
 * Unpaid requests expire after the configured number of days.
 */
class ManualPayments
{
    public function __construct(
        private readonly ManualPaymentMethods $methods,
        private readonly PrepaidSubscriptions $prepaid,
        private readonly PaymentGateways $gateways,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * Ask for a payment. Reuses an open request for the same price.
     */
    public function create(User $user, PlanPrice $price, string $method, ?CustomerSubscription $renewing = null): BillingPayment
    {
        if (! in_array($method, $this->methods->available(), true)) {
            throw new InvalidArgumentException('This payment method is not available.');
        }

        if ((int) $price->amount < 1) {
            throw new InvalidArgumentException('Free plans do not need a payment.');
        }

        if ($renewing !== null) {
            if ($renewing->user_id !== $user->id) {
                throw new AuthorizationException('This subscription belongs to another account.');
            }

            if ($renewing->renewsAutomatically() || ! $this->prepaid->canExtend($renewing)) {
                throw new InvalidArgumentException('This subscription cannot be renewed this way.');
            }
        } elseif ($this->hasPaidSubscription($user)) {
            throw new InvalidArgumentException('You already have a subscription. Renew or cancel it instead.');
        }

        return DB::transaction(function () use ($user, $price, $method, $renewing): BillingPayment {
            User::query()->whereKey($user->id)->lockForUpdate()->first();

            $open = BillingPayment::query()->open()
                ->where('user_id', $user->id)
                ->where('plan_price_id', $price->id)
                ->where('method', $method)
                ->where('subscription_id', $renewing?->getKey())
                ->latest('id')
                ->first();

            if ($open !== null) {
                return $open;
            }

            // A member has one open request at a time.
            BillingPayment::query()->where('user_id', $user->id)->where('status', BillingPayment::AWAITING)
                ->update(['status' => BillingPayment::CANCELED]);

            $payment = BillingPayment::query()->create([
                'user_id' => $user->id,
                'plan_id' => $price->plan_id,
                'plan_price_id' => $price->id,
                'subscription_id' => $renewing?->getKey(),
                'method' => $method,
                'reference' => $this->newReference(),
                'amount' => (int) $price->amount,
                'currency' => $this->gateways->currency(),
                'status' => BillingPayment::AWAITING,
                'instructions' => $this->methods->instructionsFor($method),
                'expires_at' => now()->addDays($this->methods->expiryDays()),
            ]);

            $this->audit->record('billing.manual_payment_requested', $user, $payment, ['method' => $method, 'reference' => $payment->reference]);

            return $payment;
        });
    }

    public function markSent(User $user, BillingPayment $payment, string $payerReference, ?string $note): BillingPayment
    {
        $this->ensureOwner($user, $payment);

        $this->changeOpen($payment, [
            'status' => BillingPayment::SUBMITTED,
            'payer_reference' => Str::limit(trim($payerReference), 200, ''),
            'payer_note' => filled($note) ? Str::limit(trim((string) $note), 1000, '') : null,
            'submitted_at' => now(),
        ]);

        $this->audit->record('billing.manual_payment_submitted', $user, $payment, ['reference' => $payment->reference]);

        return $payment;
    }

    public function cancel(User $user, BillingPayment $payment): void
    {
        $this->ensureOwner($user, $payment);

        $this->changeOpen($payment, ['status' => BillingPayment::CANCELED]);
        $this->audit->record('billing.manual_payment_canceled', $user, $payment, ['reference' => $payment->reference]);
    }

    /**
     * An admin saw the money arrive.
     */
    public function confirm(User $admin, BillingPayment $payment, ?string $note = null): CustomerSubscription
    {
        $this->ensureReviewer($admin);

        if (! $payment->refresh()->isOpen()) {
            throw new InvalidArgumentException('This payment was already '.$payment->status.'.');
        }

        $subscription = $this->prepaid->apply($payment, 'manual');

        $payment->refresh()->forceFill([
            'reviewed_by' => $admin->getKey(),
            'reviewed_at' => now(),
            'review_note' => filled($note) ? trim((string) $note) : null,
        ])->save();

        $this->audit->record('billing.manual_payment_confirmed', $admin, $payment, ['reference' => $payment->reference, 'subscription' => $subscription->getKey()]);

        $this->notify($payment->user, new BillingNotice(
            'Payment received',
            [
                'We received your payment '.$payment->reference.' of '.$payment->formattedAmount().'.',
                'Your '.($payment->plan->name ?? 'plan').' subscription is active until '.$subscription->current_period_end->toFormattedDayDateString().'.',
            ],
            'View your subscription',
            route('subscriptions.show', $subscription),
        ));

        return $subscription;
    }

    public function reject(User $admin, BillingPayment $payment, string $reason): void
    {
        $this->ensureReviewer($admin);

        $this->changeOpen($payment, [
            'status' => BillingPayment::REJECTED,
            'reviewed_by' => $admin->getKey(),
            'reviewed_at' => now(),
            'review_note' => trim($reason),
        ]);

        $this->audit->record('billing.manual_payment_rejected', $admin, $payment, ['reference' => $payment->reference]);

        $this->notify($payment->user, new BillingNotice(
            'We could not confirm your payment',
            ['We could not confirm payment '.$payment->reference.'.', 'Reason: '.trim($reason)],
            'See the details',
            route('billing.payments.show', $payment),
        ));
    }

    /**
     * Close requests nobody paid in time. Returns how many expired.
     */
    public function expireStale(): int
    {
        return BillingPayment::query()
            ->where('status', BillingPayment::AWAITING)
            ->where('expires_at', '<', now())
            ->update(['status' => BillingPayment::EXPIRED]);
    }

    public function notify(mixed $user, BillingNotice $notice): void
    {
        if (! $user instanceof User) {
            return;
        }

        try {
            $user->notify($notice);
        } catch (\Throwable $e) {
            Log::warning('Billing email could not be sent', ['user_id' => $user->id, 'subject' => $notice->subject, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Change a payment that is still open, as it is now in the database: it
     * may have been confirmed since the page was opened.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function changeOpen(BillingPayment $payment, array $attributes): void
    {
        $changed = DB::transaction(function () use ($payment, $attributes): bool {
            $locked = BillingPayment::query()->lockForUpdate()->findOrFail($payment->getKey());

            return $locked->isOpen() && $locked->forceFill($attributes)->save();
        });

        $payment->refresh();

        if (! $changed) {
            throw new InvalidArgumentException('This payment was already '.$payment->status.'.');
        }
    }

    private function hasPaidSubscription(User $user): bool
    {
        return CustomerSubscription::query()
            ->where('user_id', $user->id)
            ->whereIn('status', CustomerSubscription::CURRENT_SLOT_STATUSES)
            ->whereNull('ended_at')
            ->get()
            ->contains(fn (CustomerSubscription $subscription) => data_get($subscription->metadata, 'provider') !== 'free');
    }

    private function newReference(): string
    {
        do {
            $reference = 'CP-'.strtoupper(Str::random(8));
        } while (preg_match('/^CP-[A-Z0-9]{8}$/', $reference) !== 1 || BillingPayment::query()->where('reference', $reference)->exists());

        return $reference;
    }

    private function ensureOwner(User $user, BillingPayment $payment): void
    {
        if ($payment->user_id !== $user->id) {
            throw new AuthorizationException('This payment belongs to another account.');
        }
    }

    private function ensureReviewer(User $admin): void
    {
        if (! $admin->can('reviewPayments', BillingPayment::class)) {
            throw new AuthorizationException('You cannot review payments.');
        }
    }
}
