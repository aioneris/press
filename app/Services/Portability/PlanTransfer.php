<?php

namespace App\Services\Portability;

use App\Models\PlanFeature;
use App\Models\PlanPrice;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Billing\PaymentGateways;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Subscription plans and prices in an export: their names, prices, trials
 * and features. Never anybody's subscription or payment, nor what Stripe or Paystack call a plan: those
 * belong to the account of one website, which makes its own.
 *
 * Plans are matched by their slug. An import updates and adds, and removes
 * nothing: a plan may have subscribers.
 */
final class PlanTransfer
{
    public const INTERVALS = ['monthly' => 'Monthly', 'annually' => 'Yearly'];

    private const FIELDS = ['name', 'description', 'sort_order', 'is_active', 'is_most_popular', 'cta_type', 'contact_url', 'contact_button_text'];

    /** What changed, in words. */
    private const LABELS = [
        'name' => 'name', 'description' => 'description', 'sort_order' => 'order', 'is_active' => 'whether it is active', 'is_most_popular' => 'whether it is recommended',
        'cta_type' => 'button', 'contact_url' => 'contact link', 'contact_button_text' => 'button text',
    ];

    public function __construct(private readonly PaymentGateways $gateways) {}

    /** Plans are for those who may manage them, not for everybody who may export. */
    public static function allowed(?User $user): bool
    {
        return $user !== null && Gate::forUser($user)->allows('viewAny', SubscriptionPlan::class) && Gate::forUser($user)->allows('create', SubscriptionPlan::class);
    }

    /** Whether this website has any. */
    public static function available(): bool
    {
        return SubscriptionPlan::query()->exists();
    }

    /**
     * @return array<string, mixed>
     */
    public function export(): array
    {
        return [
            'currency' => $this->gateways->currency(),
            'plans' => SubscriptionPlan::query()->with(['prices', 'features'])->orderBy('sort_order')->orderBy('id')->get()->map(fn (SubscriptionPlan $plan) => $this->describe($plan))->values()->all(),
        ];
    }

    /**
     * @return array<string, mixed> Validation rules for what a file says
     */
    public static function rules(): array
    {
        return [
            'pricing' => ['sometimes', 'array:currency,plans'],
            'pricing.currency' => ['required_with:pricing', 'string', 'regex:/^[A-Z]{3}$/'],
            'pricing.plans' => ['required_with:pricing', 'array', 'list', 'max:500'],
            'pricing.plans.*' => ['array:slug,prices,features,'.implode(',', self::FIELDS)],
            'pricing.plans.*.slug' => ['required', 'string', 'max:255', 'distinct'],
            'pricing.plans.*.name' => ['required', 'string', 'max:255'],
            'pricing.plans.*.description' => ['nullable', 'string', 'max:5000'],
            'pricing.plans.*.sort_order' => ['required', 'integer', 'min:0', 'max:1000000'],
            'pricing.plans.*.is_active' => ['required', 'boolean:strict'],
            'pricing.plans.*.is_most_popular' => ['required', 'boolean:strict'],
            'pricing.plans.*.cta_type' => ['required', Rule::in(['subscribe', 'contact'])],
            // A page here, a website or an email address. Never a script.
            'pricing.plans.*.contact_url' => ['nullable', 'string', 'max:255', 'regex:~^(?:/(?!/)|https?://|mailto:|tel:)~i'],
            'pricing.plans.*.contact_button_text' => ['nullable', 'string', 'max:255'],
            'pricing.plans.*.prices' => ['present', 'array', 'list', 'max:2'],
            'pricing.plans.*.prices.*' => ['array:interval,amount,trial_days,is_active'],
            'pricing.plans.*.prices.*.interval' => ['required', Rule::in(array_keys(self::INTERVALS))],
            'pricing.plans.*.prices.*.amount' => ['required', 'integer', 'min:0', 'max:99999999'],
            'pricing.plans.*.prices.*.trial_days' => ['required', 'integer', 'min:0', 'max:730'],
            'pricing.plans.*.prices.*.is_active' => ['required', 'boolean:strict'],
            'pricing.plans.*.features' => ['present', 'array', 'list', 'max:200'],
            'pricing.plans.*.features.*' => ['array:key,name,description,value'],
            'pricing.plans.*.features.*.key' => ['required', 'string', 'max:255'],
            'pricing.plans.*.features.*.name' => ['required', 'string', 'max:255'],
            'pricing.plans.*.features.*.description' => ['nullable', 'string', 'max:5000'],
            'pricing.plans.*.features.*.value' => ['nullable', 'string', 'max:255'],
        ];
    }

    /**
     * Why these prices cannot be used here, or null.
     *
     * @param  array<string, mixed>  $pricing
     */
    public function whyNot(array $pricing): ?string
    {
        $ours = $this->gateways->currency();

        return $pricing['currency'] === $ours ? null : "the prices are in {$pricing['currency']}, and this website is paid in {$ours}. Change the currency under Site Settings › Payment Gateways, or leave the prices out.";
    }

    /**
     * Make a plan what the file says.
     *
     * @param  array<string, mixed>  $item
     * @return array{new: bool, changes: list<string>} What changed, in words
     *
     * @throws ValidationException
     */
    public function put(array $item, string $currency): array
    {
        $prices = collect($item['prices'])->keyBy('interval');
        $features = collect($item['features'])->keyBy('key');

        if ($prices->count() !== count($item['prices']) || $features->count() !== count($item['features'])) {
            throw ValidationException::withMessages(['plan' => 'It has the same price or feature twice.']);
        }

        $plan = SubscriptionPlan::query()->with(['prices', 'features'])->where('slug', $item['slug'])->first();
        $was = $plan === null ? null : $this->describe($plan);
        $changes = $was === null ? [] : $this->changes($was, $item, $currency);

        if ($was !== null && $changes === []) {
            return ['new' => false, 'changes' => []];
        }

        $plan ??= new SubscriptionPlan(['slug' => $item['slug']]);
        $plan->fill(Arr::only($item, self::FIELDS))->save();

        foreach (self::INTERVALS as $interval => $label) {
            $price = $plan->prices->firstWhere('interval', $interval) ?? new PlanPrice(['plan_id' => $plan->id, 'interval' => $interval]);

            if ($prices->has($interval)) {
                $price->fill(Arr::only($prices[$interval], ['amount', 'trial_days', 'is_active']))->save();
            } elseif ($price->exists && $price->is_active) {
                // Kept, as payments may point at it, but no longer sold.
                $price->update(['is_active' => false]);
            }
        }

        foreach ($features as $key => $feature) {
            PlanFeature::query()->updateOrCreate(['plan_id' => $plan->id, 'feature_key' => $key], ['feature_name' => $feature['name'], 'description' => $feature['description'] ?? null, 'value' => $feature['value'] ?? null]);
        }

        $plan->features()->whereNotIn('feature_key', $features->keys()->all())->delete();

        return ['new' => $was === null, 'changes' => $changes];
    }

    /**
     * @return array<string, mixed>
     */
    private function describe(SubscriptionPlan $plan): array
    {
        return [
            'slug' => $plan->slug,
            'name' => $plan->name,
            'description' => $plan->description,
            'sort_order' => (int) $plan->sort_order,
            'is_active' => (bool) $plan->is_active,
            'is_most_popular' => (bool) $plan->is_most_popular,
            'cta_type' => $plan->cta_type,
            'contact_url' => $plan->contact_url,
            'contact_button_text' => $plan->contact_button_text,
            'prices' => $plan->prices->sortByDesc('interval')->map(fn (PlanPrice $price) => ['interval' => $price->interval, 'amount' => $price->amount, 'trial_days' => (int) $price->trial_days, 'is_active' => $price->is_active])->values()->all(),
            'features' => $plan->features->sortBy('id')->map(fn (PlanFeature $feature) => ['key' => $feature->feature_key, 'name' => $feature->feature_name, 'description' => $feature->description, 'value' => $feature->value])->values()->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $was
     * @param  array<string, mixed>  $now
     * @return list<string>
     */
    private function changes(array $was, array $now, string $currency): array
    {
        $changes = [];
        $money = fn (int $amount): string => number_format($amount / 100, 2).' '.$currency;

        foreach (self::INTERVALS as $interval => $label) {
            $old = collect($was['prices'])->firstWhere('interval', $interval);
            $new = collect($now['prices'])->firstWhere('interval', $interval);
            $sold = fn (?array $price): ?int => ($price['is_active'] ?? false) ? $price['amount'] : null;

            if ($sold($old) !== $sold($new)) {
                $changes[] = strtolower($label).' price '.($sold($old) === null ? 'not sold' : $money($sold($old))).' → '.($sold($new) === null ? 'not sold' : $money($sold($new)));
            } elseif ($new !== null && $old !== null && $old['amount'] !== $new['amount']) {
                $changes[] = strtolower($label).' price, which is not sold';
            } elseif ($new !== null && $old === null) {
                $changes[] = strtolower($label).' price added, not sold yet';
            }

            if ($old !== null && $new !== null && $old['trial_days'] !== $new['trial_days']) {
                $changes[] = strtolower($label)." trial {$old['trial_days']} → {$new['trial_days']} days";
            }
        }

        foreach (self::LABELS as $field => $label) {
            if ($was[$field] !== ($now[$field] ?? null)) {
                $changes[] = $label;
            }
        }

        $byKey = fn (array $features): array => collect($features)->keyBy('key')->map(fn (array $feature) => [$feature['name'], $feature['description'] ?? null, $feature['value'] ?? null])->sortKeys()->all();

        if ($byKey($was['features']) !== $byKey($now['features'])) {
            $changes[] = 'features';
        }

        return $changes;
    }
}
