<?php

namespace App\Services\Media;

use App\Blocks\BlockRegistry;
use App\Filament\Resources\ReusableSectionResource;
use App\Models\ContentCollection;
use App\Models\ContentVersion;
use App\Models\Media;
use App\Models\ReusableSection;
use App\Models\VersionedModel;
use App\Services\Content\ContentLinks;
use Illuminate\Database\Eloquent\Relations\MorphTo;

/**
 * Where a media item is used: the pages and posts whose saved versions
 * reference it, and whether that is the live version, the draft or only an
 * older version kept in the history.
 */
class MediaUsage
{
    public const LIVE = 'live';

    public const DRAFT = 'draft';

    public const HISTORY = 'history';

    public const TRASHED = 'trashed';

    public const STATE_LABELS = [
        self::LIVE => 'Live',
        self::DRAFT => 'Draft',
        self::HISTORY => 'Older version only',
        self::TRASHED => 'In the bin',
    ];

    public const STATE_COLORS = [
        self::LIVE => 'success',
        self::DRAFT => 'warning',
        self::HISTORY => 'gray',
        self::TRASHED => 'danger',
    ];

    private const FIELD_LABELS = [
        'featured_image_id' => 'Featured image',
        'seo.og_image_id' => 'Social sharing image',
    ];

    public function __construct(private readonly BlockRegistry $blocks) {}

    /**
     * Relations to eager load so that for() runs without extra queries.
     *
     * @return array<string, mixed>
     */
    public static function eagerLoads(): array
    {
        return [
            'references' => fn ($query) => $query->select(['id', 'media_id', 'content_version_id', 'field']),
            'references.contentVersion' => fn ($query) => $query->select(['id', 'versionable_type', 'versionable_id']),
            'references.contentVersion.versionable' => fn (MorphTo $morph) => $morph->withTrashed(),
        ];
    }

    /**
     * One entry per page or post, live ones first.
     *
     * @return list<array{kind: string, title: string, state: string, places: list<string>, url: string|null}>
     */
    public function for(Media $media, bool $withPlaces = true): array
    {
        $media->loadMissing(self::eagerLoads());

        /** @var array<string, array{content: VersionedModel|ReusableSection, versions: array<int, list<string>>}> $items */
        $items = [];

        foreach ($media->references as $reference) {
            $content = $reference->contentVersion?->versionable;

            if (! $content instanceof VersionedModel && ! $content instanceof ReusableSection) {
                continue;
            }

            $key = $content::class.':'.$content->getKey();
            $items[$key] ??= ['content' => $content, 'versions' => []];
            $items[$key]['versions'][$reference->content_version_id][] = $reference->field;
        }

        $usage = [];

        foreach ($items as $item) {
            $content = $item['content'];
            $state = $this->state($content, array_keys($item['versions']));
            $current = array_filter([$content->published_version_id, $content->draft_version_id]);

            $usage[] = [
                'kind' => match (true) {
                    $content instanceof ReusableSection => 'Reusable section',
                    default => ContentLinks::kind($content),
                },
                'title' => ($content instanceof ReusableSection ? $content->name : $content->draft_title) ?: 'Untitled',
                'state' => $state,
                'places' => $withPlaces ? $this->places($item['versions'], $current) : [],
                'url' => match (true) {
                    $content instanceof ReusableSection => ReusableSectionResource::getUrl('edit', ['record' => $content]),
                    $content->trashed() => null,
                    default => ContentLinks::edit($content),
                },
            ];
        }

        $order = array_flip(array_keys(self::STATE_LABELS));
        usort($usage, fn (array $a, array $b) => [$order[$a['state']], $a['title']] <=> [$order[$b['state']], $b['title']]);

        return $usage;
    }

    /**
     * @param  list<int>  $versionIds
     */
    private function state(VersionedModel|ReusableSection $content, array $versionIds): string
    {
        if ($content instanceof ReusableSection) {
            return match (true) {
                $content->isLive() && in_array($content->published_version_id, $versionIds, true) => self::LIVE,
                in_array($content->draft_version_id, $versionIds, true) => self::DRAFT,
                default => self::HISTORY,
            };
        }

        return match (true) {
            $content->trashed() => self::TRASHED,
            $content->isLive() && in_array($content->published_version_id, $versionIds, true) => self::LIVE,
            in_array($content->draft_version_id, $versionIds, true) => self::DRAFT,
            default => self::HISTORY,
        };
    }

    /**
     * Readable field names ("Featured image", "Gallery block") for the
     * versions that matter: the live and draft ones, or else all of them.
     *
     * @param  array<int, list<string>>  $versions  Fields keyed by version ID.
     * @param  array<int, int|null>  $current
     * @return list<string>
     */
    private function places(array $versions, array $current): array
    {
        $ids = array_values(array_intersect(array_keys($versions), $current)) ?: array_keys($versions);
        $snapshots = ContentVersion::query()->whereIn('id', $ids)->pluck('content', 'id');
        $places = [];

        foreach ($ids as $id) {
            foreach ($versions[$id] as $field) {
                $places[] = $this->place($field, (array) ($snapshots[$id] ?? []));
            }
        }

        return array_values(array_unique($places));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     */
    private function place(string $field, array $snapshot): string
    {
        if (isset(self::FIELD_LABELS[$field])) {
            return self::FIELD_LABELS[$field];
        }

        if (preg_match('/^values\.([a-z0-9_]+)/', $field, $match)) {
            $fields = ContentCollection::query()->with('schema')->find($snapshot['collection_id'] ?? null)?->fields() ?? [];

            return (string) (array_column($fields, 'label', 'key')[$match[1]] ?? 'Removed field');
        }

        // The innermost block holding the field: blocks.0.data.columns.1.blocks.2.data.media_id
        if (preg_match('/^(.*blocks\.\d+)\.data\./', $field, $match)) {
            $type = data_get($snapshot, $match[1].'.type');

            if (is_string($type) && $this->blocks->has($type)) {
                return $this->blocks->get($type)->name().' block';
            }
        }

        return 'Content';
    }
}
