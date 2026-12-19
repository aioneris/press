<?php

namespace App\Models;

use App\Services\Billing\ManualPaymentMethods;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Represents a customer's plan state, billing cycle, and renewal dates.
 */
class CustomerSubscription extends Model
{
    use HasFactory;

    protected $table = 'customer_subscriptions';

    protected $fillable = [
        'user_id',
        'plan_id',
        'current_subscription_key',
        'stripe_subscription_id',
        'stripe_customer_id',
        'status',
        'interval',
        'amount',
        'current_period_start',
        'current_period_end',
        'trial_ends_at',
        'canceled_at',
        'ended_at',
        'metadata',
    ];

    protected $casts = [
        'amount' => 'integer',
        'current_period_start' => 'datetime',
        'current_period_end' => 'datetime',
        'trial_ends_at' => 'datetime',
        'canceled_at' => 'datetime',
        'ended_at' => 'datetime',
        'metadata' => 'json',
    ];

    public const CURRENT_SLOT_STATUSES = [
        'trialing',
        'active',
        'past_due',
        'unpaid',
        'incomplete',
        'incomplete_expired',
    ];

    public static function currentSubscriptionKeyFor(int $userId): string
    {
        return "user:{$userId}";
    }

    public static function resolveCurrentSubscriptionKey(int $userId, string $status, mixed $endedAt = null): ?string
    {
        if (in_array($status, self::CURRENT_SLOT_STATUSES, true) && blank($endedAt)) {
            return self::currentSubscriptionKeyFor($userId);
        }

        return null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<SubscriptionPlan, $this> */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }

    public function billingEvents()
    {
        return $this->hasMany(BillingEvent::class, 'subscription_id');
    }

    public function scopeActive($query)
    {
        return $query->whereIn('status', self::CURRENT_SLOT_STATUSES);
    }

    /**
     * Subscriptions that give what their plan includes: paid or on trial, and
     * not past their period and the grace days. A first payment that never
     * went through (incomplete, unpaid) gives nothing.
     */
    public function scopeEntitled($query)
    {
        $graceDays = rescue(fn () => app(ManualPaymentMethods::class)->graceDays(), 0, report: false);

        return $query->whereIn('status', ['active', 'trialing', 'past_due'])
            ->whereNull('ended_at')
            ->where(fn ($q) => $q->whereNull('current_period_end')->orWhere('current_period_end', '>', now()->subDays($graceDays)));
    }

    public function scopeForUser($query, User $user)
    {
        return $query->where('user_id', $user->id);
    }

    public function scopeForStripeCustomer($query, string $customerId)
    {
        return $query->where('stripe_customer_id', $customerId);
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::CURRENT_SLOT_STATUSES, true) || $this->onGracePeriod();
    }

    public function isTrialing(): bool
    {
        return $this->status === 'trialing';
    }

    public function isCanceled(): bool
    {
        return $this->status === 'canceled' || $this->ended_at !== null;
    }

    public function isPastDue(): bool
    {
        return $this->status === 'past_due';
    }

    public function onGracePeriod(): bool
    {
        if (! $this->canceled_at) {
            return false;
        }

        return Carbon::now()->lt($this->current_period_end);
    }

    public function shouldOccupyCurrentSlot(): bool
    {
        return in_array($this->status, self::CURRENT_SLOT_STATUSES, true) && $this->ended_at === null;
    }

    public function getFormattedAmount(): string
    {
        $currency = $this->metadata['currency'] ?? 'USD';

        return $currency.' '.number_format($this->amount / 100, 2);
    }

    public function getNextBillingDate(): ?Carbon
    {
        if (! $this->current_period_end || $this->ended_at) {
            return null;
        }

        return $this->current_period_end;
    }

    /**
     * Charged again automatically (Stripe, recurring Paystack), as opposed
     * to prepaid: paid each period by transfer, crypto or a one-off card
     * payment, and renewed by the member.
     */
    public function renewsAutomatically(): bool
    {
        return data_get($this->metadata, 'renewal') !== 'each_period';
    }

    public function daysUntilBillingRenewal(): ?int
    {
        $nextBillingDate = $this->getNextBillingDate();

        if (! $nextBillingDate) {
            return null;
        }

        return Carbon::now()->diffInDays($nextBillingDate, false);
    }
}
