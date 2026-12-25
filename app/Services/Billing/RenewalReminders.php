<?php

namespace App\Services\Billing;

use App\Models\CustomerSubscription;
use App\Notifications\BillingNotice;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

/**
 * Tells customers before a plan that renews by itself takes money: 30 and 7
 * days before a yearly renewal, 3 days before the first payment after a free
 * trial, and every six months for a monthly plan. UK law asks for these from
 * 1 January 2027 (Digital Markets, Competition and Consumers Act 2024,
 * sections 258 and 259), and they are fair to everyone else.
 */
final class RenewalReminders
{
    private const YEARLY_DAYS = [7, 30];

    private const MONTHLY_DAYS = 7;

    private const TRIAL_DAYS = 3;

    /** A little less than six months, so that the reminder is never late. */
    private const MONTHLY_EVERY_DAYS = 150;

    public function __construct(private readonly ManualPayments $mail, private readonly PaymentGateways $gateways) {}

    /** Returns how many reminders were sent. */
    public function send(): int
    {
        $sent = 0;

        CustomerSubscription::query()
            ->whereNull('ended_at')
            ->whereNull('canceled_at')
            ->whereIn('status', ['active', 'trialing'])
            ->where('amount', '>', 0)
            ->where(fn ($query) => $query
                ->whereBetween('current_period_end', [now(), now()->addDays(max(self::YEARLY_DAYS))])
                ->orWhereBetween('trial_ends_at', [now(), now()->addDays(self::TRIAL_DAYS)]))
            ->with(['user', 'plan'])
            ->chunkById(200, function ($subscriptions) use (&$sent): void {
                foreach ($subscriptions as $subscription) {
                    $sent += $this->remind($subscription) ? 1 : 0;
                }
            });

        return $sent;
    }

    private function remind(CustomerSubscription $subscription): bool
    {
        if (! $subscription->renewsAutomatically() || in_array(data_get($subscription->metadata, 'provider'), ['free', 'local'], true)) {
            return false;
        }

        $trial = $subscription->trial_ends_at?->isFuture() ? $subscription->trial_ends_at : null;
        $on = $trial ?? $subscription->current_period_end;

        if ($subscription->user === null) {
            return false;
        }

        $key = $this->due($subscription, $on, $trial !== null);

        if ($key === null) {
            return false;
        }

        $money = number_format((int) $subscription->amount / 100, 2).' '.strtoupper((string) (data_get($subscription->metadata, 'currency') ?: $this->gateways->currency()));
        $yearly = $subscription->interval === 'annually';
        $date = $on->toFormattedDayDateString();

        $this->mail->notify($subscription->user, new BillingNotice(
            $trial !== null ? 'Your free trial ends soon' : 'Your plan renews soon',
            [
                $trial !== null
                    ? 'Your free trial of the '.($subscription->plan->name ?? '')." plan ends on {$date}. We then take {$money} for the first ".($yearly ? 'year' : 'month').'.'
                    : 'Your '.($subscription->plan->name ?? '')." plan renews on {$date}. We then take {$money}.",
                'It then renews every '.($yearly ? 'year' : 'month')." for {$money} until you cancel.",
                "If you do not want that, cancel before {$date}: open your subscription and choose Cancel Subscription. It takes effect straight away and costs nothing.",
            ],
            'Manage or cancel your plan',
            route('subscriptions.show', $subscription),
        ));

        $subscription->update(['metadata' => [...$subscription->metadata ?? [], 'renewal_reminder' => ['key' => $key, 'sent_at' => now()->toIso8601String()]]]);

        return true;
    }

    /** What the reminder to send now is called, or null when there is none to send. */
    private function due(CustomerSubscription $subscription, CarbonInterface $on, bool $trial): ?string
    {
        $days = (int) ceil(now()->diffInHours($on) / 24);
        $last = (array) data_get($subscription->metadata, 'renewal_reminder', []);

        if ($trial) {
            $key = $days <= self::TRIAL_DAYS ? 'trial:'.$on->toDateString() : null;
        } elseif ($subscription->interval === 'annually') {
            $stage = collect(self::YEARLY_DAYS)->first(fn (int $stage) => $days <= $stage);
            $key = $stage === null ? null : $on->toDateString().':'.$stage;
        } else {
            $since = isset($last['sent_at']) ? Carbon::parse($last['sent_at']) : $subscription->created_at;
            $key = $days <= self::MONTHLY_DAYS && $since?->lessThan(now()->subDays(self::MONTHLY_EVERY_DAYS)) ? $on->toDateString() : null;
        }

        return $key === ($last['key'] ?? null) ? null : $key;
    }
}
