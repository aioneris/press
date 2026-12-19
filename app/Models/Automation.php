<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * Something the website's app does by itself: one trigger in a collection,
 * conditions and a short list of actions. What it does is in its active
 * version; a run keeps the version it started with. Changed only through
 * App\Services\Automations\Automations.
 *
 * @property int $id
 * @property string $key
 * @property string $name
 * @property int $collection_id
 * @property string $trigger
 * @property int|null $active_version_id
 * @property Carbon|null $enabled_at
 * @property Carbon|null $checked_at
 * @property-read ContentCollection $collection
 * @property-read AutomationVersion|null $version
 */
class Automation extends Model
{
    protected $guarded = ['*'];

    protected $casts = ['enabled_at' => 'datetime', 'checked_at' => 'datetime'];

    /**
     * @return BelongsTo<ContentCollection, $this>
     */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(ContentCollection::class, 'collection_id');
    }

    /**
     * @return BelongsTo<AutomationVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(AutomationVersion::class, 'active_version_id');
    }

    /**
     * @return HasMany<AutomationRun, $this>
     */
    public function runs(): HasMany
    {
        return $this->hasMany(AutomationRun::class);
    }

    /**
     * @param  Builder<Automation>  $query
     */
    public function scopeEnabled(Builder $query): void
    {
        $query->whereNotNull('enabled_at');
    }

    public function isEnabled(): bool
    {
        return $this->enabled_at !== null;
    }
}
