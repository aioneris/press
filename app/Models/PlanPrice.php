<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Stores interval pricing and free-trial data for a plan.
 */
/**
 * @property int $id
 * @property int $plan_id
 * @property string $interval
 * @property int $amount
 * @property int|null $trial_days
 * @property string|null $stripe_price_id
 * @property string|null $paystack_plan_code
 * @property string|null $paystack_plan_signature
 * @property bool $is_active
 * @property-read SubscriptionPlan $plan
 */
class PlanPrice extends Model
{
    use HasFactory;

    protected $table = 'plan_prices';

    protected $fillable = [
        'plan_id',
        'interval',
        'amount',
        'trial_days',
        'stripe_price_id',
        'is_active',
    ];

    protected $casts = [
        'amount' => 'integer',
        'is_active' => 'boolean',
    ];

    protected static function booted(): void
    {
        // Stripe prices are immutable. Resolve a new ID for future purchases after an edit.
        static::updating(function (self $price): void {
            if ($price->isDirty(['amount', 'interval']) && ! $price->isDirty('stripe_price_id')) {
                $price->stripe_price_id = null;
            }
        });
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(SubscriptionPlan::class, 'plan_id');
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForInterval($query, string $interval)
    {
        return $query->where('interval', $interval);
    }

    public function getFormattedAmount(): string
    {
        return '$'.number_format($this->amount / 100, 2);
    }

    public function hasFreeTrial(): bool
    {
        return $this->trial_days > 0;
    }
}
