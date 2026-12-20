<?php

namespace App\Models;

use App\Services\Apps\AppSettings;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A kind of structured content, such as properties or jobs: its fields, its
 * address and the layout its entries share. Changed only through
 * App\Services\Collections\Collections.
 *
 * @property int $id
 * @property string $key Permanent name used by blocks and exports.
 * @property string $name
 * @property string $singular
 * @property string|null $description
 * @property string $kind
 * @property string|null $path Address entries live under; null when they have no pages.
 * @property list<string>|null $former_paths
 * @property array<string, mixed>|null $app Access rules and statuses; read through app().
 * @property int|null $active_schema_id
 * @property int|null $layout_section_id
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read CollectionSchema|null $schema
 * @property-read ReusableSection|null $layout
 */
class ContentCollection extends Model
{
    /** Things the website publishes: drafts, review and pages of their own. */
    public const KIND_CONTENT = 'content';

    /** Things the app works with, such as applications: one current row, seen only by whom a rule allows. */
    public const KIND_RECORD = 'record';

    /** What a field saved before these existed has. */
    private const FIELD_DEFAULTS = ['target' => null, 'max' => null, 'on_delete' => null, 'once' => false, 'see' => [], 'change' => []];

    protected $guarded = ['*'];

    protected $casts = ['former_paths' => 'array', 'app' => 'array'];

    public function holdsRecords(): bool
    {
        return $this->kind === self::KIND_RECORD;
    }

    /**
     * @return array{access: array<string, list<string>>, statuses: list<array{key: string, label: string, locked: bool}>, moves: list<array{key: string, label: string, from: list<string>, to: string, by: list<string>}>, title_field: string|null, on_account_delete: string}
     */
    public function app(): array
    {
        return AppSettings::complete((string) $this->kind, (array) $this->app);
    }

    /**
     * @return BelongsTo<CollectionSchema, $this>
     */
    public function schema(): BelongsTo
    {
        return $this->belongsTo(CollectionSchema::class, 'active_schema_id');
    }

    /**
     * @return HasMany<CollectionSchema, $this>
     */
    public function schemas(): HasMany
    {
        return $this->hasMany(CollectionSchema::class, 'collection_id');
    }

    /**
     * @return HasMany<Entry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(Entry::class, 'collection_id');
    }

    /**
     * @return HasMany<AppRecord, $this>
     */
    public function records(): HasMany
    {
        return $this->hasMany(AppRecord::class, 'collection_id');
    }

    /**
     * The blocks every entry's page is made of.
     *
     * @return BelongsTo<ReusableSection, $this>
     */
    public function layout(): BelongsTo
    {
        return $this->belongsTo(ReusableSection::class, 'layout_section_id');
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function fields(): array
    {
        return array_map(fn (array $field) => $field + self::FIELD_DEFAULTS, $this->schema === null ? [] : $this->schema->fields);
    }

    /**
     * Fields visitors may see, keyed by field key.
     *
     * @return array<string, array<string, mixed>>
     */
    public function publicFields(): array
    {
        return array_column(array_filter($this->fields(), fn (array $field) => (bool) $field['public']), null, 'key');
    }

    /**
     * The address of an entry without the domain, or null when the
     * collection's entries have no pages of their own.
     */
    public function entryPath(?string $slug): ?string
    {
        return $this->path === null || blank($slug) ? null : $this->path.'/'.$slug;
    }
}
