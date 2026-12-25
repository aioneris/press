<?php

namespace App\Services\Billing;

use App\Models\CustomerSubscription;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Saves the admin's subscription form.
 * Cancelling or resuming there goes through SubscriptionService, so Stripe
 * or Paystack stop (or carry on) charging too, not only our copy:
 *
 * - an end date in the past, or the status set to Canceled: it ends now;
 * - a cancel date where there was none: it ends with the period;
 * - the cancel date cleared on a plan still running: it carries on.
 *
 * Everything else on the form is saved as typed.
 */
class SubscriptionEdits
{
    public const FIELDS = ['plan_id', 'status', 'interval', 'amount', 'current_period_start', 'current_period_end', 'trial_ends_at', 'canceled_at', 'ended_at'];

    /** Left to SubscriptionService when it cancels or resumes. */
    private const ENDING = ['status', 'canceled_at', 'ended_at'];

    public function __construct(
        private readonly SubscriptionService $subscriptions,
        private readonly AuditLogger $audit,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     *
     * @throws \Throwable when the gateway refuses; nothing is saved then
     */
    public function save(CustomerSubscription $subscription, array $data, ?User $by = null): CustomerSubscription
    {
        $endedAt = $this->date($data['ended_at'] ?? null);
        $running = $subscription->ended_at === null && $subscription->status !== 'canceled';

        $now = $running && (($data['status'] ?? null) === 'canceled' || ($endedAt !== null && $endedAt->isPast()));
        $later = ! $now && $running && $subscription->canceled_at === null && $this->date($data['canceled_at'] ?? null) !== null;
        $resume = ! $now && $running && $subscription->canceled_at !== null
            && $this->date($data['canceled_at'] ?? null) === null
            && in_array($data['status'] ?? null, ['active', 'trialing'], true);

        if ($now || $later) {
            $this->subscriptions->cancel($subscription, immediately: $now);
            $this->audit->record('billing.subscription_canceled', $by, $subscription, ['immediately' => $now, 'by_admin' => true]);
        } elseif ($resume) {
            $this->subscriptions->resume($subscription);
            $this->audit->record('billing.subscription_resumed', $by, $subscription, ['by_admin' => true]);
        }

        $fields = ($now || $later || $resume) ? array_diff(self::FIELDS, self::ENDING) : self::FIELDS;
        $values = array_intersect_key($data, array_flip($fields));

        foreach (['current_period_start', 'current_period_end', 'trial_ends_at', 'canceled_at', 'ended_at'] as $key) {
            if (array_key_exists($key, $values)) {
                $values[$key] = $this->date($values[$key]);
            }
        }

        $subscription->refresh()->update($values);

        return $subscription->refresh();
    }

    private function date(mixed $value): ?CarbonInterface
    {
        return match (true) {
            $value instanceof CarbonInterface => $value,
            blank($value) => null,
            default => Carbon::parse((string) $value),
        };
    }
}
