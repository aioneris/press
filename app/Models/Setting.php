<?php

namespace App\Models;

use App\Services\FireImageUpdatedEvent;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Stores encrypted application settings with cached lookups.
 */
class Setting extends Model
{
    use FireImageUpdatedEvent, HasFactory;

    protected $table = 'settings';

    /** Every setting, still encrypted, in one cache entry. */
    public const CACHE_KEY = 'settings:encrypted';

    /** Decrypted values kept in memory before the list starts again. */
    private const DECRYPTED_LIMIT = 500;

    /** @var array<string, mixed> Decrypted values by their ciphertext. */
    private static array $decrypted = [];

    /** Bound once this application has found the settings table. */
    private const TABLE_EXISTS = 'settings.table-exists';

    /**
     * The attributes that are mass assignable.
     *
     * @var string[]
     */
    protected $fillable = [
        'key',
        'value',
        'group',
        'type',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array
     */
    protected $casts = [
        'type' => 'string',
        'value' => 'encrypted', // auto decrypt/encrypt
    ];

    protected static function booted(): void
    {
        static::saved(function (self $setting): void {
            $setting->forgetCachedValues();
        });

        static::deleted(function (self $setting): void {
            $setting->forgetCachedValues();
        });
    }

    /**
     * Retrieve a setting value by its key, using cache and a fallback default.
     *
     * @param  string  $key  The setting key.
     * @param  mixed|null  $default  The default value to return if not found.
     * @return mixed
     */
    public static function getValue(string $key, $default = null)
    {
        $encrypted = self::encryptedValues()[$key] ?? null;

        if ($encrypted === null) {
            return $default;
        }

        // Decrypted once per process for each stored value: a changed
        // setting is a new ciphertext, so nothing here can go stale.
        if (! array_key_exists($encrypted, self::$decrypted)) {
            if (count(self::$decrypted) >= self::DECRYPTED_LIMIT) {
                self::$decrypted = [];
            }

            // The model's own cast decrypts, with the encrypter it is set up to use.
            self::$decrypted[$encrypted] = (new self)->setRawAttributes(['value' => $encrypted])->value;
        }

        return self::$decrypted[$encrypted] ?? $default;
    }

    /**
     * Every setting as stored, still encrypted, keyed by its name: one cache
     * read a request instead of one for each setting, and the cache never
     * holds a secret in plain text. Memoised for the rest of the request
     * (reset between requests and queued jobs).
     *
     * @return array<string, string|null>
     */
    private static function encryptedValues(): array
    {
        return Cache::memo()->remember(self::CACHE_KEY, 3600, fn (): array => self::query()
            ->toBase()
            ->pluck('value', 'key')
            ->all());
    }

    /**
     * Whether the settings table exists yet. Only "yes" is remembered, by
     * this application instance: it stays true once migrations have run,
     * while a fresh installation is checked again until they have.
     */
    public static function tableExists(): bool
    {
        $app = app();

        if ($app->bound(self::TABLE_EXISTS)) {
            return true;
        }

        try {
            $exists = Schema::hasTable((new self)->getTable());
        } catch (Throwable) {
            return false;
        }

        if ($exists) {
            $app->instance(self::TABLE_EXISTS, true);
        }

        return $exists;
    }

    /**
     * Forget every cached setting, now and again after the current
     * transaction commits, so a request in between cannot re-cache the
     * old values.
     */
    public static function forgetCache(): void
    {
        Cache::memo()->forget(self::CACHE_KEY);
        DB::afterCommit(fn () => Cache::memo()->forget(self::CACHE_KEY));
    }

    /**
     * Retrieve a setting value as a boolean, using cache and a fallback default.
     *
     * @param  string  $key  The setting key.
     * @param  mixed|null  $default  The default value to use if not found.
     */
    public static function getBooleanValue(string $key, $default = false): bool
    {
        return filter_var(
            static::getValue($key, $default),
            FILTER_VALIDATE_BOOLEAN
        );
    }

    public function forgetCachedValues(): void
    {
        static::forgetCache();
    }
}
