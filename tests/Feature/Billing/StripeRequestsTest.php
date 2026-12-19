<?php

use App\Models\CustomerSubscription;
use App\Models\PlanPrice;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Billing\SubscriptionService;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/*
 * What is asked of Stripe, answered by a stand-in for its API.
 */

class RecordingStripe implements ClientInterface
{
    /** @var list<array{method: string, url: string, params: array<string, mixed>}> */
    public array $requests = [];

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->requests[] = ['method' => $method, 'url' => $absUrl, 'params' => $params];

        $body = str_contains($absUrl, '/subscriptions')
            ? ['id' => 'sub_1', 'object' => 'subscription', 'customer' => 'cus_1', 'status' => 'active', 'current_period_start' => now()->timestamp, 'current_period_end' => now()->addMonth()->timestamp, 'trial_end' => null, 'items' => ['object' => 'list', 'data' => [['id' => 'si_1', 'object' => 'subscription_item']]]]
            : ['id' => 'cus_1', 'object' => 'customer'];

        return [json_encode($body), 200, []];
    }

    /** @return array<string, mixed> */
    public function lastSubscription(): array
    {
        return collect($this->requests)->last(fn (array $request) => $request['method'] === 'post' && str_contains($request['url'], '/subscriptions'))['params'];
    }
}

beforeEach(function () {
    config(['services.stripe.secret' => 'sk_test_abcdefghijklmnop1234']);
    ApiRequestor::setHttpClient($this->stripe = new RecordingStripe);
    $this->member = User::factory()->create();
    $this->member->forceFill(['stripe_id' => 'cus_1'])->save();
    $this->plan = SubscriptionPlan::factory()->create(['is_active' => true]);
    PlanPrice::factory()->create(['plan_id' => $this->plan->id, 'interval' => 'monthly', 'amount' => 5000, 'trial_days' => 14, 'is_active' => true, 'stripe_price_id' => 'price_1']);
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

test('moving to a dearer plan is paid for straight away or does not happen', function () {
    $subscription = CustomerSubscription::factory()->create(['user_id' => $this->member->id, 'stripe_subscription_id' => 'sub_1', 'status' => 'active', 'ended_at' => null, 'metadata' => ['provider' => 'stripe']]);

    app(SubscriptionService::class)->swapPlan($subscription, $this->plan);

    expect($this->stripe->lastSubscription())->toMatchArray(['proration_behavior' => 'always_invoice', 'payment_behavior' => 'error_if_incomplete']);
});

test('a member gets one free trial', function () {
    app(SubscriptionService::class)->subscribe($this->member, $this->plan);
    expect($this->stripe->lastSubscription()['trial_period_days'])->toBe(14);

    CustomerSubscription::query()->update(['trial_ends_at' => now()->subDay(), 'status' => 'canceled', 'ended_at' => now()]);
    app(SubscriptionService::class)->subscribe($this->member, $this->plan);
    expect($this->stripe->lastSubscription())->not->toHaveKey('trial_period_days');
});
