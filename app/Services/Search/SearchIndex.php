<?php

namespace App\Services\Search;

use App\Blocks\BlockRegistry;
use App\Models\Entry;
use App\Models\Page;
use App\Models\Post;
use App\Models\SearchDocument;
use App\Models\VersionedModel;
use App\Services\Collections\EntryIndex;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Keeps search_documents in step with what is live: only live, public
 * content without a plan lock is indexed, so a search can never reveal a
 * draft, a scheduled version, or restricted or archived content.
 */
class SearchIndex
{
    /** Searchable body text kept per item. */
    private const BODY_LIMIT = 60000;

    public function __construct(
        private readonly BlockRegistry $blocks,
        private readonly EntryIndex $entries,
    ) {}

    /**
     * Index the content as it is live now, or drop it when it is not listed.
     */
    public function sync(VersionedModel $content): void
    {
        $listed = $content::query()->listed()->with('publishedVersion')->whereKey($content->getKey())->first();
        $version = $listed?->publishedVersion;

        $address = $listed instanceof Entry ? $listed->collection->entryPath($listed->published_slug) : $listed?->published_slug;

        if ($listed === null || $version === null || blank($address)) {
            $this->remove($content::contentType(), (int) $content->getKey());

            return;
        }

        $terms = $listed instanceof Post
            ? $listed->categories()->pluck('name')->merge($listed->tags()->pluck('name'))->implode(' ')
            : null;

        SearchDocument::query()->updateOrCreate(
            ['content_type' => $content::contentType(), 'content_id' => $content->getKey()],
            [
                'slug' => $address,
                'title' => Str::limit((string) $version->get('title'), 497),
                'excerpt' => $version->get('excerpt') ?: null,
                'terms' => $terms ?: null,
                'body' => Str::limit(trim((string) preg_replace('/\s+/u', ' ', $listed instanceof Entry
                    ? $this->entries->searchText($listed->collection, $version)
                    : $this->blocks->plainText((array) $version->get('blocks', [])))), self::BODY_LIMIT, ''),
                'published_at' => $listed->first_published_at ?? $listed->published_at,
            ],
        );
    }

    /**
     * Index by morph type ("page", "post", "entry") and ID, as content events carry them.
     */
    public function syncById(string $type, int $id): void
    {
        $class = Relation::getMorphedModel($type);

        if ($class === null || ! is_subclass_of($class, VersionedModel::class)) {
            return;
        }

        $content = $class::query()->withTrashed()->find($id);

        $content === null ? $this->remove($type, $id) : $this->sync($content);
    }

    public function remove(string $type, int $id): void
    {
        SearchDocument::query()->where('content_type', $type)->where('content_id', $id)->delete();
    }

    /**
     * Rebuild the whole index. Returns the number of items indexed.
     */
    public function rebuild(): int
    {
        SearchDocument::query()->delete();

        // The migration that adds search runs this before the one that adds entries.
        $classes = Schema::hasTable('entries') ? [Page::class, Post::class, Entry::class] : [Page::class, Post::class];

        foreach ($classes as $class) {
            $class::query()->listed()->lazyById(200)->each(fn (VersionedModel $content) => $this->sync($content));
        }

        return SearchDocument::query()->count();
    }
}
