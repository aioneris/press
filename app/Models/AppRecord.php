<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One item of a record collection, such as a job application. A single
 * current row with a change history; no drafts and no public address.
 * Changed only through App\Services\Apps\Records.
 *
 * @property int $id
 * @property int $collection_id
 * @property int|null $schema_id
 * @property int|null $user_id
 * @property string|null $status
 * @property string|null $label
 * @property array<string, mixed> $values
 * @property string|null $search_text
 * @property int $lock_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read ContentCollection $collection
 * @property-read User|null $owner
 */
class AppRecord extends Model
{
    public const TYPE = 'record';

    protected $guarded = ['*'];

    protected $attributes = ['lock_version' => 0];

    protected $casts = ['values' => 'array', 'lock_version' => 'integer'];

    /**
     * @return BelongsTo<ContentCollection, $this>
     */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(ContentCollection::class, 'collection_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * @return HasMany<AppRecordEvent, $this>
     */
    public function events(): HasMany
    {
        return $this->hasMany(AppRecordEvent::class, 'record_id');
    }

    /**
     * @return HasMany<AppFile, $this>
     */
    public function files(): HasMany
    {
        return $this->hasMany(AppFile::class, 'record_id');
    }

    /**
     * What the record is called in lists: its title field, or its number.
     */
    public function name(): string
    {
        return filled($this->label) ? (string) $this->label : $this->collection->singular.' '.$this->getKey();
    }
}
