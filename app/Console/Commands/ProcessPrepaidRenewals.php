<?php

namespace App\Console\Commands;

use App\Models\CustomerSubscription;
use App\Notifications\BillingNotice;
use App\Services\Billing\ManualPaymentMethods;
use App\Services\Billing\ManualPayments;
use App\Services\Billing\RenewalReminders;
use Illuminate\Console\Command;

/**
 * Daily upkeep for subscriptions. Those that renew by themselves: remind
 * members before they are charged (RenewalReminders). Those paid one period
 * at a time: remind members 7 days and 1 day before the period ends, end the ones
 * left unpaid after the grace days, and expire unpaid payment requests.
 */
class ProcessPrepaidRenewals extends Command
{
    protected $signature = 'billing:renewals';

    protected $description = 'Send renewal reminders and end unpaid prepaid subscriptions';

    /** Smallest first: the closest window that applies wins. */
    private const REMIND_AT_DAYS = [1, 7];

    public function handle(ManualPayments $payments, ManualPaymentMethods $methods): int
    {
        $expired = $payments->expireStale();
        $graceDays = $methods->graceDays();
        $reminded = app(RenewalReminders::class)->send();
        $ended = 0;

        CustomerSubscription::query()
            ->where('stripe_subscription_id', 'like', 'prepaid%')
            ->whereNull('ended_at')
            ->where('status', '!=', 'canceled')
            ->with(['user', 'plan'])
            ->chunkById(200, function ($subscriptions) use ($payments, $graceDays, &$reminded, &$ended) {
                foreach ($subscriptions as $subscription) {
                    if ($subscription->renewsAutomatically()) {
                        continue;
                    }

                    $stopping = (bool) data_get($subscription->metadata, 'cancel_at_period_end');
                    $endsAt = $subscription->current_period_end->copy()->addDays($stopping ? 0 : $graceDays);

                    if ($endsAt->isPast()) {
                        $this->end($subscription, $payments, $stopping);
                        $ended++;

                        continue;
                    }

                    if (! $stopping && $this->remind($subscription, $payments)) {
                        $reminded++;
                    }
                }
            });

        $this->components->info("Reminders sent: {$reminded}. Subscriptions ended: {$ended}. Requests expired: {$expired}.");

        return self::SUCCESS;
    }

    private function remind(CustomerSubscription $subscription, ManualPayments $payments): bool
    {
        $daysLeft = (int) ceil(now()->diffInHours($subscription->current_period_end, false) / 24);
        $stage = collect(self::REMIND_AT_DAYS)->first(fn (int $days) => $daysLeft <= $days && $daysLeft >= 0);

        if ($stage === null) {
            return false;
        }

        $period = $subscription->current_period_end->toDateString();
        $sent = (array) data_get($subscription->metadata, 'reminded', []);

        if (($sent['period'] ?? null) === $period && in_array($stage, (array) ($sent['stages'] ?? []), true)) {
            return false;
        }

        $payments->notify($subscription->user, new BillingNotice(
            'Your plan renews soon',
            [
                'Your '.($subscription->plan->name ?? 'plan').' subscription is paid until '.$subscription->current_period_end->toFormattedDayDateString().'.',
                'Nothing renews automatically, so renew before then to keep access.',
            ],
            'Renew now',
            route('subscriptions.show', $subscription),
        ));

        $stages = ($sent['period'] ?? null) === $period ? (array) ($sent['stages'] ?? []) : [];

        $subscription->update(['metadata' => array_merge($subscription->metadata ?? [], [
            'reminded' => ['period' => $period, 'stages' => array_values(array_unique([...$stages, $stage]))],
        ])]);

        return true;
    }

    private function end(CustomerSubscription $subscription, ManualPayments $payments, bool $canceled): void
    {
        $subscription->update([
            'status' => 'canceled',
            'canceled_at' => $subscription->canceled_at ?? now(),
            'ended_at' => now(),
            'current_subscription_key' => null,
        ]);

        $payments->notify($subscription->user, new BillingNotice(
            'Your subscription has ended',
            [$canceled
                ? 'Your '.($subscription->plan->name ?? '').' subscription has ended as you asked.'
                : 'Your '.($subscription->plan->name ?? '').' subscription ended because the last period was not renewed.'],
            'See plans',
            route('pricing.show'),
        ));
    }
}
