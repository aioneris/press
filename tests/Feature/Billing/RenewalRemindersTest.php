<?php

use App\Models\CustomerSubscription;
use App\Models\User;
use App\Notifications\BillingNotice;
use Illuminate\Support\Facades\Notification;

/*
 * Customers are told before a plan that renews by itself takes money
 * (App\Services\Billing\RenewalReminders, run by billing:renewals).
 */

function renewingPlan(User $user, array $with = []): CustomerSubscription
{
    return CustomerSubscription::factory()->create([
        'user_id' => $user->id, 'interval' => 'monthly', 'amount' => 5000, 'status' => 'active', 'ended_at' => null, 'canceled_at' => null, 'trial_ends_at' => null,
        'stripe_subscription_id' => 'sub_'.$user->id, 'current_period_start' => now()->subDays(5), 'current_period_end' => now()->addDays(25), 'metadata' => ['provider' => 'stripe', 'currency' => 'USD'], ...$with,
    ]);
}

test('customers are told before a plan that renews by itself takes money', function (array $plan, int $sent) {
    Notification::fake();
    $user = User::factory()->create();
    renewingPlan($user, array_map(fn ($value) => $value instanceof Closure ? $value() : $value, $plan));

    $this->artisan('billing:renewals');
    $this->artisan('billing:renewals');

    Notification::assertSentToTimes($user, BillingNotice::class, $sent);

    if ($sent > 0) {
        Notification::assertSentTo($user, BillingNotice::class, fn (BillingNotice $notice) => str_contains(implode(' ', $notice->lines), '50.00 USD') && str_contains(implode(' ', $notice->lines), 'cancel before'));
    }
})->with([
    'a year, 29 days before' => [['interval' => 'annually', 'current_period_end' => fn () => now()->addDays(29)], 1],
    'a year, 60 days before' => [['interval' => 'annually', 'current_period_end' => fn () => now()->addDays(60)], 0],
    'a free trial, 2 days before' => [['trial_ends_at' => fn () => now()->addDays(2), 'current_period_end' => fn () => now()->addDays(2), 'status' => 'trialing'], 1],
    'a new monthly plan' => [['current_period_end' => fn () => now()->addDays(5), 'created_at' => fn () => now()->subDays(25)], 0],
    'a monthly plan after five months' => [['current_period_end' => fn () => now()->addDays(5), 'created_at' => fn () => now()->subDays(160)], 1],
    'a canceled plan' => [['interval' => 'annually', 'current_period_end' => fn () => now()->addDays(5), 'canceled_at' => fn () => now()], 0],
]);

test('a yearly renewal is announced twice', function () {
    Notification::fake();
    $user = User::factory()->create();
    renewingPlan($user, ['interval' => 'annually', 'current_period_end' => now()->addDays(29)]);
    $this->artisan('billing:renewals');
    $this->travel(23)->days();
    $this->artisan('billing:renewals');
    $this->artisan('billing:renewals');

    Notification::assertSentToTimes($user, BillingNotice::class, 2);
});
