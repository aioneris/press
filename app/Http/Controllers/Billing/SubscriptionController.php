<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\BillingPayment;
use App\Models\CustomerSubscription;
use App\Models\SubscriptionPlan;
use App\Services\Billing\ManualPaymentMethods;
use App\Services\Billing\PrepaidSubscriptions;
use App\Services\Billing\SubscriptionService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use Inertia\Inertia;

/**
 * Handles customer subscription actions and billing views.
 */
class SubscriptionController extends Controller
{
    public function __construct(
        private SubscriptionService $subscriptionService
    ) {}

    /** The signed-in member's own subscriptions; viewAny is the admin's list of everyone's. */
    public function index()
    {
        $this->subscriptionService->normalizeCurrentSubscriptions(auth()->user());

        $subscriptions = auth()->user()
            ->subscriptions()
            ->with('plan.prices', 'plan.features')
            ->latest()
            ->paginate(15);

        return Inertia::render('Billing/Subscriptions', [
            'subscriptions' => $subscriptions,
        ]);
    }

    public function show(CustomerSubscription $subscription)
    {
        $this->authorize('view', $subscription);

        $subscription->load('plan.prices', 'plan.features', 'billingEvents');

        $prepaid = ! $subscription->renewsAutomatically();

        return Inertia::render('Billing/SubscriptionDetail', [
            'subscription' => $subscription,
            'availablePlans' => SubscriptionPlan::active()
                ->when(! $prepaid, fn ($q) => $q->where('id', '!=', $subscription->plan_id))
                ->with(['prices' => fn ($q) => $q->active(), 'features'])
                ->get(),
            'prepaid' => $prepaid ? [
                'can_renew' => app(PrepaidSubscriptions::class)->canExtend($subscription),
                'grace_days' => app(ManualPaymentMethods::class)->graceDays(),
                'payments' => BillingPayment::query()
                    ->where('subscription_id', $subscription->id)
                    ->orWhere(fn ($q) => $q->where('user_id', $subscription->user_id)->where('reference', data_get($subscription->metadata, 'last_payment')))
                    ->latest('id')
                    ->limit(6)
                    ->get()
                    ->map(fn (BillingPayment $payment) => [
                        'id' => $payment->id,
                        'reference' => $payment->reference,
                        'method' => ManualPaymentMethods::LABELS[$payment->method] ?? 'Card (Paystack)',
                        'status' => $payment->status,
                        'status_label' => BillingPayment::STATUS_LABELS[$payment->status] ?? $payment->status,
                        'amount' => $payment->amount,
                        'currency' => $payment->currency,
                        'created_at' => $payment->created_at?->toIso8601String(),
                        'url' => $payment->method === 'paystack' ? null : route('billing.payments.show', $payment),
                    ]),
            ] : null,
        ]);
    }

    public function swapPlan(Request $request, CustomerSubscription $subscription)
    {
        $this->authorize('swapPlan', $subscription);

        $request->validate([
            'plan_id' => [
                'required',
                Rule::exists('subscription_plans', 'id')->where('is_active', true),
            ],
            'interval' => 'required|in:monthly,annually',
            'prorate' => 'boolean',
        ]);

        try {
            $newPlan = SubscriptionPlan::active()->findOrFail($request->plan_id);
            $updated = $this->subscriptionService->swapPlan(
                $subscription,
                $newPlan,
                $request->interval,
                $request->boolean('prorate', true)
            );

            return response()->json([
                'success' => true,
                'subscription' => $updated,
                'message' => 'Plan updated successfully',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Subscription plan swap failed', [
                'subscription_id' => $subscription->id,
                'user_id' => $subscription->user_id,
                'plan_id' => $request->input('plan_id'),
                'interval' => $request->input('interval'),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'We could not update your subscription plan right now. Please try again.',
            ], 422);
        }
    }

    public function changeBillingCycle(Request $request, CustomerSubscription $subscription)
    {
        $this->authorize('changeBillingCycle', $subscription);

        $request->validate([
            'interval' => 'required|in:monthly,annually',
        ]);

        try {
            $updated = $this->subscriptionService->changeBillingCycle(
                $subscription,
                $request->interval
            );

            return response()->json([
                'success' => true,
                'subscription' => $updated,
                'message' => 'Billing cycle updated successfully',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Subscription billing cycle change failed', [
                'subscription_id' => $subscription->id,
                'user_id' => $subscription->user_id,
                'interval' => $request->input('interval'),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'We could not update your billing cycle right now. Please try again.',
            ], 422);
        }
    }

    public function cancel(Request $request, CustomerSubscription $subscription)
    {
        $this->authorize('cancel', $subscription);

        $request->validate([
            'immediately' => 'boolean',
        ]);

        try {
            $this->subscriptionService->cancel(
                $subscription,
                $request->boolean('immediately', false)
            );

            return response()->json([
                'success' => true,
                'message' => $request->boolean('immediately', false)
                    ? 'Subscription canceled immediately'
                    : 'Subscription will be canceled at the end of the billing period',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Subscription cancellation failed', [
                'subscription_id' => $subscription->id,
                'user_id' => $subscription->user_id,
                'immediately' => $request->boolean('immediately', false),
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'We could not cancel your subscription right now. Please try again.',
            ], 422);
        }
    }

    public function resume(CustomerSubscription $subscription)
    {
        $this->authorize('resume', $subscription);

        try {
            $updated = $this->subscriptionService->resume($subscription);

            return response()->json([
                'success' => true,
                'subscription' => $updated,
                'message' => 'Subscription resumed successfully',
            ]);
        } catch (\Throwable $e) {
            Log::warning('Subscription resume failed', [
                'subscription_id' => $subscription->id,
                'user_id' => $subscription->user_id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'error' => 'We could not resume your subscription right now. Please try again.',
            ], 422);
        }
    }

    public function invoices(CustomerSubscription $subscription)
    {
        $this->authorize('viewInvoices', $subscription);

        $subscription->loadMissing('user', 'plan');
        $invoices = collect();
        $upcomingInvoice = null;

        try {
            $provider = data_get($subscription->metadata, 'provider');
            $hasStripeCustomer = ! empty($subscription->user?->stripe_id);
            $hasStripeSubscription = ! empty($subscription->stripe_subscription_id);

            if ($provider !== 'local' && $subscription->renewsAutomatically() && $hasStripeCustomer && $hasStripeSubscription) {
                $invoices = collect($this->subscriptionService->getStripeInvoices($subscription));
                $upcomingInvoice = $this->subscriptionService->getUpcomingStripeInvoice($subscription);
            }
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch Stripe invoices', [
                'subscription_id' => $subscription->id,
                'user_id' => $subscription->user_id,
                'error' => $e->getMessage(),
            ]);
        }

        $invoicePayload = $invoices->map(function ($invoice) {
            $stripeInvoice = method_exists($invoice, 'asStripeInvoice')
                ? $invoice->asStripeInvoice()
                : $invoice;

            return [
                'id' => data_get($stripeInvoice, 'id'),
                'number' => data_get($stripeInvoice, 'number'),
                'amount' => (int) data_get($stripeInvoice, 'amount_paid', data_get($stripeInvoice, 'total', 0)),
                'subtotal' => (int) data_get($stripeInvoice, 'subtotal', 0),
                'total' => (int) data_get($stripeInvoice, 'total', 0),
                'amount_due' => (int) data_get($stripeInvoice, 'amount_due', 0),
                'amount_paid' => (int) data_get($stripeInvoice, 'amount_paid', 0),
                'status' => data_get($stripeInvoice, 'status', 'draft'),
                'created' => (int) data_get($stripeInvoice, 'created', now()->timestamp),
                'paid_at' => data_get($stripeInvoice, 'status_transitions.paid_at'),
                'period_start' => data_get($stripeInvoice, 'period_start'),
                'period_end' => data_get($stripeInvoice, 'period_end'),
                'attempt_count' => (int) data_get($stripeInvoice, 'attempt_count', 0),
                'description' => data_get($stripeInvoice, 'description'),
                'invoice_pdf' => data_get($stripeInvoice, 'invoice_pdf'),
                'hosted_invoice_url' => data_get($stripeInvoice, 'hosted_invoice_url'),
                'currency' => strtoupper((string) data_get($stripeInvoice, 'currency', 'usd')),
            ];
        })->values();

        $upcomingInvoicePayload = $upcomingInvoice ? [
            'amount' => (int) data_get($upcomingInvoice, 'amount_due', data_get($upcomingInvoice, 'total', 0)),
            'currency' => strtoupper((string) data_get($upcomingInvoice, 'currency', 'usd')),
            'next_payment_attempt' => data_get($upcomingInvoice, 'next_payment_attempt'),
            'period_end' => data_get($upcomingInvoice, 'period_end'),
        ] : null;

        return Inertia::render('Billing/Invoices', [
            'subscription' => $subscription,
            'invoices' => $invoicePayload,
            'upcomingInvoice' => $upcomingInvoicePayload,
        ]);
    }
}
