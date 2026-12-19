<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * A role members hold in the website's app, such as employer or candidate.
 * Separate from staff roles: it never opens the admin panel.
 *
 * @property int $id
 * @property string $key Permanent name used by access rules.
 * @property string $name
 * @property string|null $description
 * @property bool $joinable
 */
class AppRole extends Model
{
    use SoftDeletes;

    protected $fillable = ['name', 'description', 'joinable'];

    protected $casts = ['joinable' => 'boolean'];

    protected static function booted(): void
    {
        static::creating(function (AppRole $role): void {
            $role->key ??= self::freeKey($role->name);
        });

        static::deleting(function (AppRole $role): void {
            $role->users()->detach();
        });
    }

    /**
     * @return BelongsToMany<User, $this>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'app_role_user');
    }

    /**
     * A key no role has or had: access rules, pages and blocks may still
     * name a deleted one.
     */
    private static function freeKey(string $name): string
    {
        $base = Str::limit(trim((string) preg_replace('/^[^a-z]+/', '', Str::slug($name, '_')), '_'), 36, '') ?: 'role';
        $key = $base;

        for ($n = 2; self::withTrashed()->where('key', $key)->exists(); $n++) {
            $key = "{$base}_{$n}";
        }

        return $key;
    }
}
