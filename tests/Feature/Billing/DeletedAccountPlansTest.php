<?php

use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Models\CustomerSubscription;
use App\Models\User;
use App\Services\Billing\Paystack\PaystackBilling;
use App\Services\Billing\PlanNotEnded;
use App\Services\Billing\PrepaidSubscriptions;
use Filament\Actions\DeleteAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Facades\Filament;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Stripe\ApiRequestor;
use Stripe\HttpClient\ClientInterface;

/*
 * Nobody is charged for an account that is gone: its plans end with it, and
 * when a payment provider cannot confirm that, the account stays.
 */

class StripeAnswering implements ClientInterface
{
    /** @var list<string> */
    public array $requests = [];

    /** @param array<string, mixed> $body */
    public function __construct(private readonly int $status, private readonly array $body) {}

    public function request($method, $absUrl, $headers, $params, $hasFile, $apiMode = 'v1', $maxNetworkRetries = null)
    {
        $this->requests[] = $method.' '.parse_url($absUrl, PHP_URL_PATH);

        return [json_encode($this->body), $this->status, []];
    }
}

/** @param array<string, mixed> $body */
function stripeAnswers(int $status, array $body): StripeAnswering
{
    ApiRequestor::setHttpClient($stripe = new StripeAnswering($status, $body));

    return $stripe;
}

/** @param array<string, mixed> $overrides */
function planOf(User $user, string $provider, array $overrides = []): CustomerSubscription
{
    return CustomerSubscription::factory()->create(array_replace([
        'user_id' => $user->id,
        'current_subscription_key' => 'user:'.$user->id,
        'stripe_subscription_id' => $provider === 'paystack' ? 'SUB_1' : 'sub_1',
        'stripe_customer_id' => $provider === 'paystack' ? 'CUS_1' : 'cus_1',
        'metadata' => ['provider' => $provider, 'paystack_email_token' => 'tok_old'],
    ], $overrides));
}

/** @param array<string, mixed> $subscription */
function paystackHas(array $subscription): void
{
    Http::fake([
        'api.paystack.co/subscription/disable' => Http::response(['status' => true]),
        'api.paystack.co/subscription*' => Http::response(['status' => true, 'data' => $subscription]),
    ]);
}

function paystackWasToldToStop(string $code): void
{
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/subscription/disable') && $request['code'] === $code && $request['token'] === 'tok_1');
}

beforeEach(function () {
    Http::preventStrayRequests();
    config(['services.stripe.secret' => 'sk_test_abcdefghijklmnop1234', 'services.paystack.secret' => 'sk_test_paystack']);
    $this->member = User::factory()->create(['email_verified_at' => now()]);
});

afterEach(fn () => ApiRequestor::setHttpClient(null));

test('deleting an account ends its Stripe plan at once', function (string $delete) {
    $stripe = stripeAnswers(200, ['id' => 'sub_1', 'object' => 'subscription', 'status' => 'canceled', 'ended_at' => now()->timestamp]);
    $plan = planOf($this->member, 'stripe');

    $this->member->{$delete}();

    expect($stripe->requests)->toBe(['delete /v1/subscriptions/sub_1']);

    if ($delete === 'delete') {
        $this->assertSoftDeleted($this->member);
        expect($plan->refresh())->status->toBe('canceled')->ended_at->not->toBeNull()->current_subscription_key->toBeNull();
        // Emptying the trash later has nothing left to end.
        $this->member->forceDelete();
        expect($stripe->requests)->toHaveCount(1);
    }

    $this->assertDatabaseMissing('users', ['id' => $this->member->id]);
})->with(['delete', 'forceDelete']);

test('a plan Stripe ended before does not keep the account', function () {
    stripeAnswers(404, ['error' => ['type' => 'invalid_request_error', 'code' => 'resource_missing', 'message' => 'No such subscription']]);
    $plan = planOf($this->member, 'stripe');

    $this->member->delete();

    $this->assertSoftDeleted($this->member);
    expect($plan->refresh()->ended_at)->not->toBeNull();
});

test('a Paystack plan is stopped with the code Paystack has now', function (string $status) {
    paystackHas(['subscription_code' => 'SUB_1', 'email_token' => 'tok_1', 'status' => $status]);
    $plan = planOf($this->member, 'paystack');

    $this->member->delete();

    paystackWasToldToStop('SUB_1');
    $this->assertSoftDeleted($this->member);
    expect($plan->refresh()->ended_at)->not->toBeNull();
})->with(['active', 'attention']);

test('a Paystack plan that was stopped before is not stopped again', function () {
    paystackHas(['subscription_code' => 'SUB_1', 'email_token' => 'tok_1', 'status' => 'non-renewing']);
    planOf($this->member, 'paystack');

    $this->member->delete();

    Http::assertSentCount(1);
    $this->assertSoftDeleted($this->member);
});

test('a Paystack plan that is still being set up is looked up and stopped', function () {
    paystackHas([['subscription_code' => 'SUB_new', 'email_token' => 'tok_1', 'status' => 'active']]);
    planOf($this->member, 'paystack', ['stripe_subscription_id' => 'paystack_pending_ref', 'metadata' => ['provider' => 'paystack', 'paystack_plan_code' => 'PLN_1']]);

    $this->member->delete();

    paystackWasToldToStop('SUB_new');
});

test('a Paystack plan set up after the account went is stopped when Paystack says so', function () {
    paystackHas([]);
    $plan = planOf($this->member, 'paystack', ['stripe_subscription_id' => 'paystack_pending_ref', 'metadata' => ['provider' => 'paystack', 'paystack_plan_code' => 'PLN_1']]);
    $this->member->delete();

    $body = (string) json_encode(['event' => 'subscription.create', 'data' => ['subscription_code' => 'SUB_late', 'email_token' => 'tok_1', 'customer' => ['customer_code' => 'CUS_1']]]);
    app(PaystackBilling::class)->handleWebhook(json_decode($body, true), $body);

    paystackWasToldToStop('SUB_late');
    expect($plan->refresh())->stripe_subscription_id->toBe('SUB_late')->status->toBe('canceled');
});

test('free and prepaid plans end without asking anyone', function (array $metadata) {
    $plan = planOf($this->member, 'free', ['metadata' => $metadata]);

    $this->member->delete();

    expect($plan->refresh())->status->toBe('canceled')->ended_at->not->toBeNull();
})->with([
    'free' => [['provider' => 'free']],
    'bank transfer' => [['provider' => 'manual', 'renewal' => PrepaidSubscriptions::RENEWAL]],
    'one-off Paystack payment' => [['provider' => 'paystack', 'renewal' => PrepaidSubscriptions::RENEWAL]],
]);

test('the account stays when the provider cannot end its plan', function (string $provider) {
    stripeAnswers(500, ['error' => ['type' => 'api_error', 'message' => 'Down']]);
    Http::fake(['api.paystack.co/*' => Http::response(['status' => false, 'message' => 'Down'], 500)]);
    $plan = planOf($this->member, $provider);

    expect(fn () => $this->member->delete())->toThrow(PlanNotEnded::class)
        ->and($this->member->fresh())->not->toBeNull()
        ->and($plan->refresh())->status->toBe('active')->ended_at->toBeNull();
})->with(['stripe', 'paystack']);

test('people who delete their own account are told why it stayed, still signed in', function (string $url, string $field) {
    jobBoard();
    stripeAnswers(500, ['error' => ['type' => 'api_error', 'message' => 'Down']]);
    planOf($this->member, 'stripe');

    $this->actingAs($this->member)->delete($url, [$field => 'password'])->assertSessionHasErrors([$field => 'The account was not deleted, because its paid plan could not be ended. Try again in a few minutes.']);

    $this->assertAuthenticatedAs($this->member);
    $this->assertNotSoftDeleted($this->member);

    stripeAnswers(200, ['id' => 'sub_1', 'object' => 'subscription', 'status' => 'canceled', 'ended_at' => now()->timestamp]);
    $this->delete($url, [$field => 'password'])->assertRedirect('/');

    $this->assertGuest();
    $this->assertSoftDeleted($this->member);
})->with([
    'settings' => ['/settings/profile', 'password'],
    'website account' => ['/account', 'confirm'],
]);

test('staff are told when an account stays because of its plan', function () {
    Filament::setCurrentPanel('admin');
    $this->actingAs(cmsUser(User::superAdminRoleName()));
    stripeAnswers(500, ['error' => ['type' => 'api_error', 'message' => 'Down']]);
    planOf($this->member, 'stripe');
    $other = User::factory()->create();

    Livewire::test(EditUser::class, ['record' => $this->member->getKey()])->callAction(DeleteAction::class)->assertNotified("{$this->member->name} was not deleted");
    Livewire::test(EditUser::class, ['record' => $this->member->getKey()])->callAction(ForceDeleteAction::class)->assertNotified("{$this->member->name} was not deleted");
    Livewire::test(ListUsers::class)->callTableBulkAction('delete', [$this->member, $other])->assertNotified("{$this->member->name} was not deleted");

    $this->assertNotSoftDeleted($this->member);
    $this->assertSoftDeleted($other);
});
