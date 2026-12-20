<?php

use App\Models\BillingPayment;
use App\Models\CustomerSubscription;
use App\Models\PlanPrice;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\WebhookLog;
use App\Services\Billing\Paystack\PaystackBilling;
use App\Services\Billing\SubscriptionService;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

const PAYSTACK_SECRET = 'sk_test_abcdefghijklmnop1234';

beforeEach(function () {
    config([
        'services.paystack.public' => 'pk_test_abcdefghijklmnop1234',
        'services.paystack.secret' => PAYSTACK_SECRET,
        'services.stripe.public' => null,
        'services.stripe.secret' => null,
    ]);
    setSetting('payments.paystack.enabled', '1');
    setSetting('payments.currency', 'NGN');

    $this->plan = SubscriptionPlan::factory()->create(['is_active' => true]);
    $this->price = PlanPrice::factory()->create([
        'plan_id' => $this->plan->id,
        'interval' => 'monthly',
        'amount' => 500000,
        'trial_days' => 0,
        'is_active' => true,
    ]);
    $this->member = User::factory()->create(['email_verified_at' => now()]);
});

function paystackTransaction(User $user, PlanPrice $price, array $overrides = []): array
{
    $transaction = array_replace_recursive([
        'status' => 'success',
        'reference' => 'cps_ref_123456',
        'amount' => $price->amount,
        'currency' => 'NGN',
        'paid_at' => now()->toIso8601String(),
        'customer' => ['id' => 77, 'customer_code' => 'CUS_abc123'],
        'plan_object' => ['id' => 9],
        'metadata' => ['user_id' => $user->id, 'plan_id' => $price->plan_id, 'price_id' => $price->id, 'interval' => 'monthly'],
    ], $overrides);
    $transaction['metadata']['signature'] ??= paystackSignature($transaction['reference'], $transaction['metadata']);

    return $transaction;
}

function paystackSubscription(CustomerSubscription|array $overrides = []): CustomerSubscription
{
    return CustomerSubscription::factory()->create(array_merge([
        'status' => 'active',
        'ended_at' => null,
        'stripe_subscription_id' => 'SUB_live123',
        'stripe_customer_id' => 'CUS_abc123',
        'metadata' => ['provider' => 'paystack', 'currency' => 'NGN', 'paystack_email_token' => 'tok_email'],
    ], $overrides));
}

function signedPaystackWebhook(array $event): TestResponse
{
    $body = json_encode($event);

    return test()->call('POST', '/webhooks/paystack', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_PAYSTACK_SIGNATURE' => hash_hmac('sha512', $body, PAYSTACK_SECRET),
    ], $body);
}

test('checkout offers paystack when it is configured', function () {
    $this->actingAs($this->member)
        ->get(route('checkout.show', ['plan_id' => $this->plan->id, 'interval' => 'monthly']))
        ->assertOk()
        ->assertInertia(fn ($page) => $page
            ->where('currency', 'NGN')
            ->where('gateways.0.key', 'paystack')
            ->where('publishableKey', null));
});

test('initialize creates the paystack plan once and returns the payment page', function () {
    Http::fake([
        'api.paystack.co/plan' => Http::response(['status' => true, 'data' => ['plan_code' => 'PLN_abc']]),
        'api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/xyz']]),
    ]);

    $this->actingAs($this->member)
        ->postJson(route('billing.paystack.initialize'), ['plan_id' => $this->plan->id, 'interval' => 'monthly'])
        ->assertOk()
        ->assertJson(['success' => true, 'redirect' => 'https://checkout.paystack.com/xyz']);

    expect($this->price->fresh()->paystack_plan_code)->toBe('PLN_abc');

    $this->actingAs($this->member)
        ->postJson(route('billing.paystack.initialize'), ['plan_id' => $this->plan->id, 'interval' => 'monthly'])
        ->assertOk();

    Http::assertSentCount(3);
    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/transaction/initialize')
        && $request['plan'] === 'PLN_abc'
        && $request['currency'] === 'NGN'
        && $request['metadata']['user_id'] === $this->member->id
        && $request->hasHeader('Authorization', 'Bearer '.PAYSTACK_SECRET));
});

test('initialize is refused when paystack is switched off', function () {
    setSetting('payments.paystack.enabled', '0');
    Http::fake();

    $this->actingAs($this->member)
        ->postJson(route('billing.paystack.initialize'), ['plan_id' => $this->plan->id, 'interval' => 'monthly'])
        ->assertStatus(422)
        ->assertJson(['success' => false]);

    Http::assertNothingSent();
});

test('initialize is refused while a paid subscription is current', function () {
    paystackSubscription(['user_id' => $this->member->id, 'current_subscription_key' => 'user:'.$this->member->id]);
    Http::fake();

    $this->actingAs($this->member)
        ->postJson(route('billing.paystack.initialize'), ['plan_id' => $this->plan->id, 'interval' => 'monthly'])
        ->assertStatus(422)
        ->assertJsonPath('error', 'You already have a subscription. Cancel it first to choose another plan.');
});

test('the callback verifies the payment and replaces a free plan', function () {
    $free = CustomerSubscription::factory()->create([
        'user_id' => $this->member->id,
        'status' => 'active',
        'ended_at' => null,
        'current_subscription_key' => 'user:'.$this->member->id,
        'metadata' => ['provider' => 'free'],
    ]);

    Http::fake([
        'api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackTransaction($this->member, $this->price)]),
        'api.paystack.co/subscription*' => Http::response(['status' => true, 'data' => [
            ['status' => 'active', 'subscription_code' => 'SUB_live123', 'email_token' => 'tok_email', 'next_payment_date' => now()->addMonth()->toIso8601String()],
        ]]),
    ]);

    $response = $this->actingAs($this->member)->get(route('billing.paystack.callback', ['reference' => 'cps_ref_123456']));

    $subscription = CustomerSubscription::query()->where('metadata->provider', 'paystack')->sole();
    $response->assertRedirect(route('subscriptions.show', $subscription));

    expect($subscription->user_id)->toBe($this->member->id)
        ->and($subscription->status)->toBe('active')
        ->and($subscription->stripe_subscription_id)->toBe('SUB_live123')
        ->and(data_get($subscription->metadata, 'paystack_email_token'))->toBe('tok_email')
        ->and($this->member->fresh()->paystack_customer_code)->toBe('CUS_abc123')
        ->and($free->fresh()->status)->toBe('canceled')
        ->and($free->fresh()->current_subscription_key)->toBeNull();

    // Coming back again does not create a second subscription.
    $this->actingAs($this->member)->get(route('billing.paystack.callback', ['reference' => 'cps_ref_123456']));
    expect(CustomerSubscription::query()->where('metadata->provider', 'paystack')->count())->toBe(1);
});

test('the callback rejects a payment made by another account', function () {
    $other = User::factory()->create();
    Http::fake([
        'api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackTransaction($other, $this->price)]),
    ]);

    $this->actingAs($this->member)
        ->get(route('billing.paystack.callback', ['reference' => 'cps_ref_123456']))
        ->assertRedirect(route('pricing.show'))
        ->assertSessionHas('error');

    expect(CustomerSubscription::query()->count())->toBe(0);
});

test('the callback rejects an underpayment or another currency', function (array $overrides) {
    Http::fake([
        'api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackTransaction($this->member, $this->price, $overrides)]),
        'api.paystack.co/subscription*' => Http::response(['status' => true, 'data' => []]),
    ]);

    $this->actingAs($this->member)
        ->get(route('billing.paystack.callback', ['reference' => 'cps_ref_123456']))
        ->assertRedirect(route('pricing.show'));

    expect(CustomerSubscription::query()->count())->toBe(0);
})->with([
    'underpaid' => [['amount' => 100]],
    'other currency' => [['currency' => 'USD']],
    'failed' => [['status' => 'abandoned']],
]);

test('a payment not started on this website activates nothing', function (array $overrides) {
    Http::fake([
        'api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackTransaction($this->member, $this->price, $overrides)]),
        'api.paystack.co/subscription*' => Http::response(['status' => true, 'data' => []]),
    ]);

    $this->actingAs($this->member)
        ->get(route('billing.paystack.callback', ['reference' => 'cps_ref_123456']))
        ->assertRedirect(route('pricing.show'));
    signedPaystackWebhook(['event' => 'charge.success', 'data' => paystackTransaction($this->member, $this->price, $overrides)])->assertOk();

    expect(CustomerSubscription::query()->count())->toBe(0);
})->with([
    'unsigned' => [['metadata' => ['signature' => '']]],
    'signed for another payment' => [['metadata' => ['signature' => str_repeat('a', 64)]]],
]);

test('an old payment does not bring a paid plan back after moving to a free one', function () {
    $free = SubscriptionPlan::factory()->create(['is_active' => true]);
    PlanPrice::factory()->create(['plan_id' => $free->id, 'interval' => 'monthly', 'amount' => 0, 'is_active' => true]);
    Http::fake([
        'api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackTransaction($this->member, $this->price)]),
        'api.paystack.co/subscription*' => Http::response(['status' => true, 'data' => []]),
    ]);
    $callback = route('billing.paystack.callback', ['reference' => 'cps_ref_123456']);

    $this->actingAs($this->member)->get($callback);
    app(SubscriptionService::class)->subscribeToFreePlan($this->member, $free);
    $this->get($callback);

    $current = CustomerSubscription::query()->whereNotNull('current_subscription_key')->sole();
    expect($current->plan_id)->toBe($free->id)
        ->and(CustomerSubscription::query()->count())->toBe(1);
});

test('a card payment cannot settle another request by using its reference', function () {
    $dear = PlanPrice::factory()->create(['plan_id' => SubscriptionPlan::factory()->create(['is_active' => true])->id, 'interval' => 'monthly', 'amount' => 9000000, 'is_active' => true]);
    $request = BillingPayment::query()->create([
        'user_id' => $this->member->id, 'plan_id' => $dear->plan_id, 'plan_price_id' => $dear->id, 'method' => 'bank',
        'reference' => 'CP-ABCDEFGH', 'amount' => 9000000, 'currency' => 'NGN', 'status' => BillingPayment::AWAITING, 'expires_at' => now()->addDay(),
    ]);
    // Even with a good signature.
    Http::fake(['api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => paystackTransaction($this->member, $this->price, ['reference' => 'CP-ABCDEFGH', 'metadata' => ['once' => true]])])]);

    $this->actingAs($this->member)->get(route('billing.paystack.callback', ['reference' => 'CP-ABCDEFGH']))->assertRedirect(route('pricing.show'));

    expect($request->fresh()->status)->toBe(BillingPayment::AWAITING)
        ->and(CustomerSubscription::query()->count())->toBe(0);
});

test('webhooks need a valid signature', function () {
    $this->call('POST', '/webhooks/paystack', [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_PAYSTACK_SIGNATURE' => 'forged',
    ], json_encode(['event' => 'charge.success', 'data' => []]))->assertStatus(400);

    expect(WebhookLog::query()->count())->toBe(0);
});

test('a charge.success webhook activates the subscription once', function () {
    Http::fake(['api.paystack.co/subscription*' => Http::response(['status' => true, 'data' => []])]);
    $event = ['event' => 'charge.success', 'data' => paystackTransaction($this->member, $this->price)];

    signedPaystackWebhook($event)->assertOk();
    signedPaystackWebhook($event)->assertOk();

    $subscription = CustomerSubscription::query()->sole();
    expect($subscription->stripe_subscription_id)->toBe('paystack_pending_cps_ref_123456')
        ->and(WebhookLog::query()->sole()->provider)->toBe('paystack');

    // subscription.create fills in the real code and email token.
    signedPaystackWebhook(['event' => 'subscription.create', 'data' => [
        'subscription_code' => 'SUB_new', 'email_token' => 'tok_new', 'customer' => ['customer_code' => 'CUS_abc123'],
    ]])->assertOk();

    expect($subscription->fresh()->stripe_subscription_id)->toBe('SUB_new')
        ->and(data_get($subscription->fresh()->metadata, 'paystack_email_token'))->toBe('tok_new');
});

test('renewal webhooks keep the subscription in sync', function () {
    $subscription = paystackSubscription(['user_id' => $this->member->id, 'current_subscription_key' => 'user:'.$this->member->id]);

    signedPaystackWebhook(['event' => 'invoice.payment_failed', 'data' => ['subscription' => ['subscription_code' => 'SUB_live123']]])->assertOk();
    expect($subscription->fresh()->status)->toBe('past_due');

    $next = now()->addMonth()->startOfSecond();
    signedPaystackWebhook(['event' => 'invoice.update', 'data' => ['paid' => true, 'subscription' => ['subscription_code' => 'SUB_live123', 'next_payment_date' => $next->toIso8601String()]]])->assertOk();
    expect($subscription->fresh()->status)->toBe('active')
        ->and($subscription->fresh()->current_period_end->equalTo($next))->toBeTrue();

    signedPaystackWebhook(['event' => 'subscription.disable', 'data' => ['subscription_code' => 'SUB_live123']])->assertOk();
    expect($subscription->fresh()->status)->toBe('canceled')
        ->and($subscription->fresh()->current_subscription_key)->toBeNull();
});

test('a member can cancel a paystack subscription at the period end', function () {
    $subscription = paystackSubscription(['user_id' => $this->member->id, 'current_subscription_key' => 'user:'.$this->member->id]);
    Http::fake(['api.paystack.co/subscription/disable' => Http::response(['status' => true, 'data' => []])]);

    $this->actingAs($this->member)
        ->postJson(route('subscriptions.cancel', $subscription))
        ->assertOk()
        ->assertJson(['success' => true]);

    Http::assertSent(fn (HttpRequest $request) => $request['code'] === 'SUB_live123' && $request['token'] === 'tok_email');
    expect($subscription->fresh()->canceled_at)->not->toBeNull()
        ->and(data_get($subscription->fresh()->metadata, 'cancel_at_period_end'))->toBeTrue();
});

test('a subscription that already ends with its period can still be ended at once', function () {
    $subscription = paystackSubscription(['user_id' => $this->member->id, 'current_subscription_key' => 'user:'.$this->member->id]);
    Http::fake(['api.paystack.co/subscription/disable' => Http::response(['status' => true, 'data' => []])]);

    app(PaystackBilling::class)->cancel($subscription, immediately: false);
    // Paystack refuses to stop it twice, so it is not asked again.
    app(PaystackBilling::class)->cancel($subscription->fresh(), immediately: true);

    Http::assertSentCount(1);
    expect($subscription->fresh()->status)->toBe('canceled')
        ->and($subscription->fresh()->ended_at)->not->toBeNull();
});

test('paystack subscriptions cannot swap plans', function () {
    $subscription = paystackSubscription(['user_id' => $this->member->id, 'current_subscription_key' => 'user:'.$this->member->id]);
    $other = SubscriptionPlan::factory()->create(['is_active' => true]);
    PlanPrice::factory()->create(['plan_id' => $other->id, 'interval' => 'monthly', 'amount' => 900000, 'is_active' => true]);
    Http::fake();

    $this->actingAs($this->member)
        ->postJson(route('subscriptions.swap-plan', $subscription), ['plan_id' => $other->id, 'interval' => 'monthly'])
        ->assertStatus(422);

    expect($subscription->fresh()->plan_id)->toBe($subscription->plan_id);
    Http::assertNothingSent();
});
