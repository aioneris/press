<?php

use App\Filament\Pages\PaymentMethods;
use App\Filament\Resources\BillingPaymentResource\Pages\ListBillingPayments;
use App\Models\BillingPayment;
use App\Models\CustomerSubscription;
use App\Models\PlanPrice;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Notifications\BillingNotice;
use App\Services\Billing\ManualPaymentMethods;
use App\Services\Billing\ManualPayments;
use App\Services\Billing\SubscriptionService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;

beforeEach(function () {
    config([
        'services.paystack.public' => 'pk_test_abcdefghijklmnop1234',
        'services.paystack.secret' => 'sk_test_abcdefghijklmnop1234',
        'services.stripe.public' => 'pk_test_abcdefghijklmnop1234',
        'services.stripe.secret' => 'sk_test_abcdefghijklmnop1234',
    ]);
    setSetting('payments.currency', 'NGN');
    Notification::fake();

    $this->superAdmin = cmsUser('admin');
    $this->plan = SubscriptionPlan::factory()->create(['is_active' => true, 'name' => 'Pro']);
    $this->price = PlanPrice::factory()->create(['plan_id' => $this->plan->id, 'interval' => 'monthly', 'amount' => 500000, 'trial_days' => 0, 'is_active' => true]);
    $this->yearly = PlanPrice::factory()->create(['plan_id' => $this->plan->id, 'interval' => 'annually', 'amount' => 5000000, 'trial_days' => 0, 'is_active' => true]);
    $this->member = User::factory()->create(['email_verified_at' => now()]);
});

/**
 * Turn the bank and crypto methods on.
 *
 * @param  array<string, mixed>  $overrides
 */
function enableManualPayments(array $overrides = []): void
{
    app(ManualPaymentMethods::class)->save(test()->superAdmin, array_replace_recursive(ManualPaymentMethods::defaults(), [
        'bank' => ['enabled' => true, 'account_name' => 'Press Ltd', 'bank_name' => 'First Bank', 'account_number' => '0123456789', 'instructions' => 'Quote the reference.'],
        'crypto' => ['enabled' => true, 'wallets' => [['asset' => 'usdt', 'network' => 'TRC20', 'address' => 'TXyz1234567890abcdef']]],
    ], $overrides));
}

function requestPayment(string $method = 'bank', ?CustomerSubscription $renew = null, ?PlanPrice $price = null): BillingPayment
{
    return app(ManualPayments::class)->create(test()->member, $price ?? test()->price, $method, $renew);
}

test('bank details need the account fields and crypto needs a valid wallet', function (array $input) {
    app(ManualPaymentMethods::class)->save($this->superAdmin, array_replace_recursive(ManualPaymentMethods::defaults(), $input));
})->throws(ValidationException::class)->with([
    'bank without account number' => [['bank' => ['enabled' => true, 'account_name' => 'A', 'bank_name' => 'B']]],
    'crypto without wallets' => [['crypto' => ['enabled' => true, 'wallets' => []]]],
    'wallet with spaces' => [['crypto' => ['enabled' => true, 'wallets' => [['asset' => 'BTC', 'network' => 'Bitcoin', 'address' => 'bc1 q<script>']]]]],
]);

test('checkout offers bank and crypto next to the card gateways', function () {
    setSetting('payments.paystack.enabled', '1');
    enableManualPayments();

    $this->actingAs($this->member)->get(route('checkout.show', ['plan_id' => $this->plan->id, 'interval' => 'monthly']))
        ->assertInertia(fn (Assert $page) => $page
            ->component('Billing/Checkout')
            ->where('gateways.0.key', 'stripe')
            ->where('gateways.1.key', 'paystack')
            ->where('gateways.2.key', 'bank')
            ->where('gateways.3.key', 'crypto')
            ->where('eachPeriod', false));
});

test('paying each period hides stripe, which always saves cards', function () {
    setSetting('payments.paystack.enabled', '1');
    enableManualPayments(['card_renewal' => ManualPaymentMethods::RENEW_EACH_PERIOD]);

    $this->actingAs($this->member)->get(route('checkout.show', ['plan_id' => $this->plan->id, 'interval' => 'monthly']))
        ->assertInertia(fn (Assert $page) => $page->count('gateways', 3)->where('gateways.0.key', 'paystack')->where('eachPeriod', true));

    $this->actingAs($this->member)
        ->postJson(route('subscribe'), ['plan_id' => $this->plan->id, 'interval' => 'monthly', 'payment_method' => 'pm_123'])
        ->assertStatus(422);
});

test('a member gets the bank details with a reference to quote', function () {
    enableManualPayments();

    $response = $this->actingAs($this->member)->post(route('billing.payments.store'), ['plan_id' => $this->plan->id, 'interval' => 'monthly', 'method' => 'bank']);

    $payment = BillingPayment::query()->sole();
    $response->assertRedirect(route('billing.payments.show', $payment));

    expect($payment->reference)->toMatch('/^CP-[A-Z0-9]{8}$/')
        ->and($payment->amount)->toBe(500000)
        ->and($payment->currency)->toBe('NGN')
        ->and($payment->status)->toBe(BillingPayment::AWAITING)
        ->and($payment->expires_at->isFuture())->toBeTrue();

    $this->get(route('billing.payments.show', $payment))->assertInertia(fn (Assert $page) => $page
        ->component('Billing/ManualPayment')
        ->where('payment.reference', $payment->reference)
        ->where('payment.instructions.fields.2.value', '0123456789'));

    // Asking again reuses the open request.
    $this->post(route('billing.payments.store'), ['plan_id' => $this->plan->id, 'interval' => 'monthly', 'method' => 'bank']);
    expect(BillingPayment::query()->count())->toBe(1);
});

test('details already given out do not change when the admin edits them', function () {
    enableManualPayments();
    $payment = requestPayment();

    enableManualPayments(['bank' => ['account_number' => '9999999999']]);

    expect($payment->fresh()->instructions['fields'][2]['value'])->toBe('0123456789');
});

test('switched-off methods and free plans cannot be paid by transfer', function () {
    expect(fn () => requestPayment('bank'))->toThrow(InvalidArgumentException::class);

    enableManualPayments();
    $free = PlanPrice::factory()->create(['plan_id' => SubscriptionPlan::factory()->create()->id, 'interval' => 'monthly', 'amount' => 0]);

    expect(fn () => requestPayment('bank', null, $free))->toThrow(InvalidArgumentException::class);
});

test('members mark a payment as sent and only they can see it', function () {
    enableManualPayments();
    $payment = requestPayment('crypto');

    $this->actingAs($this->member)
        ->post(route('billing.payments.sent', $payment), ['payer_reference' => '0xabc123', 'payer_note' => 'Sent from Binance'])
        ->assertSessionHas('status');

    expect($payment->fresh())
        ->status->toBe(BillingPayment::SUBMITTED)
        ->payer_reference->toBe('0xabc123');

    $this->actingAs(User::factory()->create(['email_verified_at' => now()]))->get(route('billing.payments.show', $payment))->assertForbidden();
});

test('confirming a payment starts a prepaid subscription and emails the member', function () {
    enableManualPayments();
    $payment = requestPayment();
    app(ManualPayments::class)->markSent($this->member, $payment, 'TRF-1', null);

    $subscription = app(ManualPayments::class)->confirm($this->superAdmin, $payment->fresh());

    expect($subscription)
        ->status->toBe('active')
        ->plan_id->toBe($this->plan->id)
        ->and($subscription->renewsAutomatically())->toBeFalse()
        ->and($subscription->current_period_end->isSameDay(now()->addMonth()))->toBeTrue()
        ->and(data_get($subscription->metadata, 'provider'))->toBe('manual')
        ->and($payment->fresh()->status)->toBe(BillingPayment::CONFIRMED)
        ->and($payment->fresh()->reviewed_by)->toBe($this->superAdmin->id);

    Notification::assertSentTo($this->member, BillingNotice::class, fn (BillingNotice $notice) => $notice->subject === 'Payment received');

    expect(fn () => app(ManualPayments::class)->confirm($this->superAdmin, $payment->fresh()))->toThrow(InvalidArgumentException::class);
});

test('only super admins review payments', function () {
    enableManualPayments();
    $payment = requestPayment();

    app(ManualPayments::class)->confirm(cmsUser('administrator'), $payment);
})->throws(AuthorizationException::class);

test('a rejected payment tells the member why', function () {
    enableManualPayments();
    $payment = requestPayment();

    app(ManualPayments::class)->reject($this->superAdmin, $payment, 'No transfer with this reference arrived.');

    expect($payment->fresh()->status)->toBe(BillingPayment::REJECTED)
        ->and(CustomerSubscription::query()->count())->toBe(0);

    Notification::assertSentTo($this->member, BillingNotice::class, fn (BillingNotice $notice) => in_array('Reason: No transfer with this reference arrived.', $notice->lines, true));
});

test('a renewal of the same plan adds a period after the current one', function () {
    enableManualPayments();
    $subscription = app(ManualPayments::class)->confirm($this->superAdmin, requestPayment());
    $end = $subscription->current_period_end->copy();

    $renewal = requestPayment('bank', $subscription, $this->yearly);
    $renewed = app(ManualPayments::class)->confirm($this->superAdmin, $renewal);

    expect($renewed->id)->toBe($subscription->id)
        ->and($renewed->interval)->toBe('annually')
        ->and($renewed->current_period_start->equalTo($end))->toBeTrue()
        ->and($renewed->current_period_end->isSameDay($end->copy()->addYear()))->toBeTrue();
});

test('another plan starts now, and the time left is worth only what was paid for it', function () {
    enableManualPayments();
    $this->freezeSecond();
    $payments = app(ManualPayments::class);
    // A year at 5,000,000, then a month of a plan twelve times the price.
    $subscription = $payments->confirm($this->superAdmin, requestPayment('bank', null, $this->yearly));
    $dear = PlanPrice::factory()->create(['plan_id' => SubscriptionPlan::factory()->create(['is_active' => true])->id, 'interval' => 'monthly', 'amount' => 5000000, 'trial_days' => 0, 'is_active' => true]);

    $changed = $payments->confirm($this->superAdmin, requestPayment('bank', $subscription, $dear));

    // The year bought for 5,000,000 is worth one month of it: two months, not thirteen.
    expect($changed->plan_id)->toBe($dear->plan_id)
        ->and($changed->current_period_start->equalTo(now()))->toBeTrue()
        ->and(now()->diffInDays($changed->current_period_end))->toBeGreaterThan(57)->toBeLessThan(63);
});

test('a page opened before the payment was confirmed cannot cancel or reject it', function () {
    enableManualPayments();
    $payment = requestPayment();
    $stale = BillingPayment::query()->findOrFail($payment->id);
    app(ManualPayments::class)->confirm($this->superAdmin, $payment);

    expect(fn () => app(ManualPayments::class)->cancel($this->member, $stale))->toThrow(InvalidArgumentException::class);
    $stale->status = BillingPayment::AWAITING;
    expect(fn () => app(ManualPayments::class)->reject($this->superAdmin, $stale, 'No'))->toThrow(InvalidArgumentException::class)
        ->and($payment->fresh()->status)->toBe(BillingPayment::CONFIRMED);
});

test('a member with a current paid plan renews it instead of buying another', function () {
    enableManualPayments();
    app(ManualPayments::class)->confirm($this->superAdmin, requestPayment());

    expect(fn () => requestPayment())->toThrow(InvalidArgumentException::class);
});

test('prepaid subscriptions change plan at renewal, not in place', function () {
    enableManualPayments();
    $subscription = app(ManualPayments::class)->confirm($this->superAdmin, requestPayment());
    $other = SubscriptionPlan::factory()->create(['is_active' => true]);
    PlanPrice::factory()->create(['plan_id' => $other->id, 'interval' => 'monthly', 'amount' => 900000, 'is_active' => true]);

    app(SubscriptionService::class)->swapPlan($subscription, $other, 'monthly');
})->throws(InvalidArgumentException::class);

test('the subscription page offers renewal for prepaid plans', function () {
    enableManualPayments();
    $subscription = app(ManualPayments::class)->confirm($this->superAdmin, requestPayment());

    $this->actingAs($this->member)->get(route('subscriptions.show', $subscription))
        ->assertInertia(fn (Assert $page) => $page->where('prepaid.can_renew', true)->count('prepaid.payments', 1));

    $this->get(route('checkout.show', ['plan_id' => $this->plan->id, 'interval' => 'monthly', 'renew' => $subscription->id]))
        ->assertInertia(fn (Assert $page) => $page->where('renewing.id', $subscription->id)->where('eachPeriod', true));
});

test('paying each period sends paystack a one-off charge and starts a prepaid plan', function () {
    setSetting('payments.paystack.enabled', '1');
    enableManualPayments(['card_renewal' => ManualPaymentMethods::RENEW_EACH_PERIOD]);

    Http::fake(['api.paystack.co/transaction/initialize' => Http::response(['status' => true, 'data' => ['authorization_url' => 'https://checkout.paystack.com/abc']])]);

    $this->actingAs($this->member)
        ->postJson(route('billing.paystack.initialize'), ['plan_id' => $this->plan->id, 'interval' => 'monthly'])
        ->assertOk();

    Http::assertSent(fn (HttpRequest $request) => str_ends_with($request->url(), '/transaction/initialize')
        && ! isset($request['plan'])
        && $request['metadata']['once'] === true);

    Http::fake(['api.paystack.co/transaction/verify/*' => Http::response(['status' => true, 'data' => [
        'status' => 'success',
        'reference' => 'cps_once_1',
        'amount' => 500000,
        'currency' => 'NGN',
        'paid_at' => now()->toIso8601String(),
        'customer' => ['id' => 5, 'customer_code' => 'CUS_x'],
        'metadata' => ['user_id' => $this->member->id, 'plan_id' => $this->plan->id, 'price_id' => $this->price->id, 'interval' => 'monthly', 'once' => true,
            'signature' => paystackSignature('cps_once_1', ['user_id' => $this->member->id, 'price_id' => $this->price->id, 'once' => true])],
    ]])]);

    $this->get(route('billing.paystack.callback', ['reference' => 'cps_once_1']))->assertRedirect();
    $this->get(route('billing.paystack.callback', ['reference' => 'cps_once_1']));

    $subscription = CustomerSubscription::query()->sole();
    expect($subscription->renewsAutomatically())->toBeFalse()
        ->and(data_get($subscription->metadata, 'provider'))->toBe('paystack')
        ->and(BillingPayment::query()->sole())->method->toBe('paystack')->status->toBe(BillingPayment::CONFIRMED);
});

test('renewal reminders go out once at 7 days and at 1 day', function () {
    enableManualPayments();
    $subscription = app(ManualPayments::class)->confirm($this->superAdmin, requestPayment());
    Notification::fake();

    $this->travelTo($subscription->current_period_end->copy()->subDays(6));
    $this->artisan('billing:renewals')->assertSuccessful();
    $this->artisan('billing:renewals')->assertSuccessful();

    Notification::assertSentToTimes($this->member, BillingNotice::class, 1);

    $this->travelTo($subscription->current_period_end->copy()->subHours(12));
    $this->artisan('billing:renewals');

    Notification::assertSentToTimes($this->member, BillingNotice::class, 2);
});

test('unpaid prepaid plans end after the grace days', function () {
    enableManualPayments(['grace_days' => 3]);
    $subscription = app(ManualPayments::class)->confirm($this->superAdmin, requestPayment());

    $this->travelTo($subscription->current_period_end->copy()->addDays(2));
    $this->artisan('billing:renewals');
    expect($subscription->fresh()->ended_at)->toBeNull();

    $this->travelTo($subscription->current_period_end->copy()->addDays(4));
    $this->artisan('billing:renewals');

    expect($subscription->fresh())
        ->status->toBe('canceled')
        ->ended_at->not->toBeNull()
        ->current_subscription_key->toBeNull();
});

test('a prepaid plan canceled by the member ends when the period does', function () {
    enableManualPayments(['grace_days' => 5]);
    $subscription = app(ManualPayments::class)->confirm($this->superAdmin, requestPayment());

    app(SubscriptionService::class)->cancel($subscription);
    expect($subscription->fresh()->ended_at)->toBeNull();

    $this->travelTo($subscription->current_period_end->copy()->addHour());
    $this->artisan('billing:renewals');

    expect($subscription->fresh()->ended_at)->not->toBeNull();
});

test('unpaid payment requests expire', function () {
    enableManualPayments(['expiry_days' => 2]);
    $payment = requestPayment();

    $this->travel(3)->days();
    $this->artisan('billing:renewals');

    expect($payment->fresh()->status)->toBe(BillingPayment::EXPIRED);
});

test('super admins manage payment methods and review payments in the admin', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    enableManualPayments();
    $payment = requestPayment();
    app(ManualPayments::class)->markSent($this->member, $payment, 'TRF-9', null);

    $this->actingAs($this->superAdmin);
    $this->get('/admin/payments/payment-methods')->assertOk()->assertSee('Accept bank transfers');
    $this->get('/admin/payments/billing-payments')->assertOk()->assertSee($payment->reference);

    Livewire::test(PaymentMethods::class)
        ->set('data.bank.account_number', '1112223334')
        ->call('save')
        ->assertHasNoErrors();
    expect(app(ManualPaymentMethods::class)->get()['bank']['account_number'])->toBe('1112223334');

    Livewire::test(ListBillingPayments::class)
        ->callAction(TestAction::make('confirm')->table($payment), ['note' => 'Seen in the statement'])
        ->assertHasNoActionErrors();

    expect($payment->fresh()->status)->toBe(BillingPayment::CONFIRMED);
});

test('administrators cannot open the payment screens', function () {
    $this->actingAs(cmsUser('administrator'));

    $this->get('/admin/payments/payment-methods')->assertForbidden();
    $this->get('/admin/payments/billing-payments')->assertForbidden();
});
