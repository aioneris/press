<?php

namespace App\Models;

use App\Services\Collections\EntryIndex;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One item of a collection, such as a property. Drafted, reviewed,
 * scheduled and published like a page; its fields are in the snapshot's
 * "values" (see App\Services\Collections\EntryFields).
 *
 * @property int $collection_id
 * @property string|null $published_title
 * @property string|null $search_text
 * @property-read ContentCollection $collection
 */
class Entry extends VersionedModel
{
    public static function contentType(): string
    {
        return 'entry';
    }

    /**
     * @return BelongsTo<ContentCollection, $this>
     */
    public function collection(): BelongsTo
    {
        return $this->belongsTo(ContentCollection::class, 'collection_id');
    }

    /**
     * @return HasMany<EntryValue, $this>
     */
    public function values(): HasMany
    {
        return $this->hasMany(EntryValue::class);
    }

    public static function identityColumns(array $snapshot): array
    {
        return ['collection_id' => (int) $snapshot['collection_id']];
    }

    /**
     * Slugs are unique within a collection.
     */
    public static function slugPeers(array $snapshot): Builder
    {
        return static::query()->where('collection_id', (int) ($snapshot['collection_id'] ?? 0));
    }

    public function publishedColumns(?ContentVersion $version): array
    {
        return app(EntryIndex::class)->columns($this, $version);
    }

    public function syncPublishedRelations(?ContentVersion $version): void
    {
        app(EntryIndex::class)->write($this, $version);
    }
}
