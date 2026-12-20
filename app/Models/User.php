<?php

namespace App\Models;

use App\Notifications\AccountApproved;
use App\Services\Apps\MemberData;
use App\Services\Billing\SubscriptionService;
use App\Services\LoadEmailConfig;
use App\Support\Features;
use Database\Factories\UserFactory;
use Filament\Models\Contracts\FilamentUser;
use Filament\Panel;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Billable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Spatie\Permission\Exceptions\PermissionDoesNotExist;
use Spatie\Permission\Traits\HasRoles;

/**
 * Application user account model.
 *
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $waitlisted_at
 * @property string|null $phone
 * @property string|null $stripe_id
 * @property string|null $paystack_customer_code
 * @property Carbon|null $email_verified_at
 * @property Carbon|null $phone_verified_at
 * @property bool $must_change_password
 */
class User extends Authenticatable implements FilamentUser, MustVerifyEmail
{
    /** @use HasFactory<UserFactory> */
    use Billable, HasFactory, HasRoles, LoadEmailConfig, Notifiable, SoftDeletes, TwoFactorAuthenticatable;

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'phone',
        'password',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
        'two_factor_secret',
        'two_factor_recovery_codes',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string>
     */
    protected $casts = [
        'email_verified_at' => 'datetime',
        'phone_verified_at' => 'datetime',
        'password' => 'hashed',            // ← hashed cast
        'must_change_password' => 'boolean',
        'waitlisted_at' => 'datetime',
        'two_factor_secret' => 'encrypted',
        'two_factor_recovery_codes' => 'encrypted:array',
    ];

    protected static function booted()
    {
        // Choosing a new password satisfies the starter-password requirement.
        static::saving(function (User $user) {
            if ($user->exists && $user->isDirty('password')) {
                $user->must_change_password = false;
            }
        });

        static::created(function (User $user) {
            $user->assignRole('user');
        });

        // Their plans end first: if one cannot, the account stays as it is.
        // What they made in the website's app goes the way each collection says.
        static::deleting(function (User $user) {
            app(SubscriptionService::class)->endAllFor($user);
            app(MemberData::class)->erase($user);
        });
    }

    /**
     * Signed up while registration needed approval and not approved yet.
     */
    public function isWaitlisted(): bool
    {
        return $this->waitlisted_at !== null;
    }

    /**
     * Take the account off the waiting list and tell its owner.
     */
    public function approve(): void
    {
        if (! $this->isWaitlisted()) {
            return;
        }

        $this->forceFill(['waitlisted_at' => null])->save();
        $this->notify(new AccountApproved);
    }

    public function canAccessPanel(Panel $panel): bool
    {
        return Gate::forUser($this)->allows('accessPanel', static::class);
    }

    public static function superAdminRoleName(): string
    {
        return (string) config('filament-shield.super_admin.name', 'admin');
    }

    public function isSuperAdmin(): bool
    {
        // The real role only: one of the same name on another guard is not it.
        return $this->hasRole(static::superAdminRoleName(), 'web');
    }

    public function hasPrivilegedRole(): bool
    {
        return $this->roles->contains(function ($role) {
            $name = strtolower($role->name);

            return $name !== 'user';
        });
    }

    public function isStandardUser(): bool
    {
        return $this->hasRole('user') && ! $this->hasPrivilegedRole();
    }

    public function hasPermissionSafely(string $permission): bool
    {
        try {
            return $this->hasPermissionTo($permission);
        } catch (PermissionDoesNotExist) {
            return false;
        }
    }

    public function hasVerifiedEmail(): bool
    {
        // Nothing to verify while verification is off or email is untested.
        if (! Features::emailVerification()) {
            return true;
        }

        return ! is_null($this->email_verified_at);
    }

    /**
     * Records the address as verified even while verification is switched
     * off, so turning it on later does not lock out accounts verified now
     * (the starter admin is verified while the setting is still off).
     */
    public function markEmailAsVerified(): bool
    {
        if ($this->email_verified_at !== null) {
            return true;
        }

        return $this->forceFill([
            'email_verified_at' => now(),
        ])->save();
    }

    /**
     * Roles in the website's own app (employer, candidate). They never
     * open the admin panel; staff roles are roles().
     *
     * @return BelongsToMany<AppRole, $this>
     */
    public function appRoles(): BelongsToMany
    {
        return $this->belongsToMany(AppRole::class, 'app_role_user')->withPivot('created_at');
    }

    /**
     * Records this member owns in the website's app.
     *
     * @return HasMany<AppRecord, $this>
     */
    public function appRecords(): HasMany
    {
        return $this->hasMany(AppRecord::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(CustomerSubscription::class);
    }

    public function billingEvents(): HasMany
    {
        return $this->hasMany(BillingEvent::class);
    }

    public function getCurrentSubscription(): ?CustomerSubscription
    {
        return $this->subscriptions()
            ->whereIn('status', CustomerSubscription::CURRENT_SLOT_STATUSES)
            ->latest()
            ->first();
    }

    public function hasActiveSubscription(): bool
    {
        return $this->subscriptions()
            ->whereIn('status', CustomerSubscription::CURRENT_SLOT_STATUSES)
            ->exists();
    }

    public function sendVerificationEmailWithRateLimit(): bool
    {
        $key = 'verify-email:'.$this->id;
        $attemptCacheKey = "{$key}:attempts";

        if ((int) cache()->get($attemptCacheKey, 0) >= 3) {
            return false;
        }

        $incrementAttempts = function () use ($attemptCacheKey): void {
            cache()->add($attemptCacheKey, 0, now()->addMinutes(15));
            cache()->increment($attemptCacheKey);
        };

        if (
            app()->environment(['local', 'testing']) &&
            in_array(config('mail.default'), ['array', 'log'], true)
        ) {
            $incrementAttempts();

            return true;
        }

        try {
            $this->loadEmailConfig();

            // Attempt to send
            $this->sendEmailVerificationNotification();

            $incrementAttempts();

            return true;
        } catch (\Throwable $e) {
            // Log failure, never crash request
            Log::warning('Email verification failed', [
                'user_id' => $this->id,
                'exception' => $e->getMessage(),
            ]);

            return false;
        }
    }
}
