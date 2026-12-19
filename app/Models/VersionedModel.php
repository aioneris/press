<?php

namespace App\Models;

use App\Enums\ContentState;
use App\Enums\ContentVisibility;
use App\Enums\DraftStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;

/**
 * A content item (page, post or collection entry) whose editable content lives in immutable
 * ContentVersion rows. The identity row only holds pointers to the draft,
 * published and scheduled versions plus a few denormalised columns used for
 * routing and listing.
 *
 * Pointer columns and the draft status are only changed by the content
 * services (App\Services\Content), never mass-assigned.
 *
 * @property int $id
 * @property int|null $author_id
 * @property int|null $draft_version_id
 * @property int|null $published_version_id
 * @property int|null $scheduled_version_id
 * @property DraftStatus $draft_status
 * @property string|null $draft_slug
 * @property string|null $draft_title
 * @property string|null $published_slug
 * @property ContentVisibility|null $published_visibility
 * @property Carbon|null $published_at
 * @property Carbon|null $first_published_at
 * @property Carbon|null $scheduled_at
 * @property Carbon|null $archived_at
 * @property int $lock_version
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property Carbon|null $deleted_at
 * @property-read User|null $author
 * @property-read ContentVersion|null $draftVersion
 * @property-read ContentVersion|null $publishedVersion
 * @property-read ContentVersion|null $scheduledVersion
 */
abstract class VersionedModel extends Model
{
    use SoftDeletes;

    protected $guarded = ['*'];

    /**
     * Short, stable type name stored in content_versions ("page", "post", "entry").
     */
    abstract public static function contentType(): string;

    /**
     * Called inside the publication transaction to update data derived from
     * the newly published version (e.g. taxonomy pivots).
     */
    abstract public function syncPublishedRelations(?ContentVersion $version): void;

    /**
     * Extra denormalised columns derived from the published version (or
     * reset when nothing is published), saved with the publication pointer.
     *
     * @return array<string, mixed>
     */
    public function publishedColumns(?ContentVersion $version): array
    {
        return [];
    }

    /**
     * Columns fixed when the content is created, taken from its first
     * snapshot (an entry's collection).
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public static function identityColumns(array $snapshot): array
    {
        return [];
    }

    /**
     * The content a slug must be unique among.
     *
     * @param  array<string, mixed>  $snapshot
     * @return Builder<static>
     */
    public static function slugPeers(array $snapshot): Builder
    {
        return static::query();
    }

    protected function casts(): array
    {
        return [
            'draft_status' => DraftStatus::class,
            'published_visibility' => ContentVisibility::class,
            'published_at' => 'datetime',
            'first_published_at' => 'datetime',
            'scheduled_at' => 'datetime',
            'archived_at' => 'datetime',
            'lock_version' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function author(): BelongsTo
    {
        return $this->belongsTo(User::class, 'author_id');
    }

    /**
     * @return MorphMany<ContentVersion, $this>
     */
    public function versions(): MorphMany
    {
        return $this->morphMany(ContentVersion::class, 'versionable');
    }

    /**
     * @return BelongsTo<ContentVersion, $this>
     */
    public function draftVersion(): BelongsTo
    {
        return $this->belongsTo(ContentVersion::class, 'draft_version_id');
    }

    /**
     * @return BelongsTo<ContentVersion, $this>
     */
    public function publishedVersion(): BelongsTo
    {
        return $this->belongsTo(ContentVersion::class, 'published_version_id');
    }

    /**
     * @return BelongsTo<ContentVersion, $this>
     */
    public function scheduledVersion(): BelongsTo
    {
        return $this->belongsTo(ContentVersion::class, 'scheduled_version_id');
    }

    public function isLive(): bool
    {
        return $this->published_version_id !== null && $this->archived_at === null;
    }

    public function isArchived(): bool
    {
        return $this->archived_at !== null;
    }

    public function hasUnpublishedChanges(): bool
    {
        return $this->draft_version_id !== $this->published_version_id;
    }

    public function state(): ContentState
    {
        return match (true) {
            $this->archived_at !== null => ContentState::Archived,
            $this->scheduled_version_id !== null => ContentState::Scheduled,
            $this->isLive() && ! $this->hasUnpublishedChanges() => ContentState::Published,
            default => ContentState::from(($this->draft_status ?? DraftStatus::Draft)->value),
        };
    }

    /**
     * Content that is live, whatever its visibility.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeLive(Builder $query): Builder
    {
        return $query->whereNotNull('published_version_id')->whereNull('archived_at');
    }

    /**
     * Live content that may appear in public listings, search, sitemap and RSS.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    public function scopeListed(Builder $query): Builder
    {
        return $this->scopeLive($query)
            ->where('published_visibility', ContentVisibility::Public->value)
            ->whereDoesntHave('plans');
    }

    /**
     * Subscription plans this content is locked to (content_plan).
     *
     * @return MorphToMany<SubscriptionPlan, $this>
     */
    public function plans(): MorphToMany
    {
        return $this->morphToMany(SubscriptionPlan::class, 'content', 'content_plan', 'content_id', 'plan_id')->withTimestamps();
    }
}
