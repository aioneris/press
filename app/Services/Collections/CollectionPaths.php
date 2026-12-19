<?php

namespace App\Services\Collections;

use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\Page;
use App\Support\Features;

/**
 * Which entry an address belongs to. Looked up on each request, after
 * pages, so a new collection works straight away even with cached routes.
 */
class CollectionPaths
{
    /**
     * The live entry at a path such as "properties/sea-view". Pages are
     * checked before this and always win.
     */
    public function entry(string $path): ?Entry
    {
        if (! Features::module('collections') || ! str_contains($path, '/')) {
            return null;
        }

        $collection = ContentCollection::query()->with('schema')->where('path', dirname($path))->first();
        $entry = $collection === null ? null : Entry::query()->live()->with('publishedVersion')
            ->where('collection_id', $collection->getKey())->where('published_slug', basename($path))->first();

        return $entry?->setRelation('collection', $collection);
    }

    /**
     * Where an entry moved to when its collection's address changed.
     */
    public function movedTo(string $path): ?string
    {
        if (! Features::module('collections') || ! str_contains($path, '/')) {
            return null;
        }

        $collection = ContentCollection::query()->whereNotNull('path')->whereNotNull('former_paths')->get()
            ->first(fn (ContentCollection $collection) => in_array(dirname($path), (array) $collection->former_paths, true));

        $live = $collection !== null && Entry::query()->live()
            ->where('collection_id', $collection->getKey())->where('published_slug', basename($path))->exists();

        return $live ? '/'.$collection->entryPath(basename($path)) : null;
    }

    /**
     * Whether a live entry already answers at this address.
     */
    public function taken(string $path): bool
    {
        if (! str_contains($path, '/')) {
            return false;
        }

        return Entry::query()->live()->where('published_slug', basename($path))
            ->whereIn('collection_id', ContentCollection::query()->where('path', dirname($path))->select('id'))
            ->exists();
    }

    /**
     * Whether a live page has the entry's address and would hide it.
     */
    public function hiddenByPage(ContentCollection $collection, string $slug): bool
    {
        $path = $collection->entryPath($slug);

        return $path !== null && Page::query()->live()->where('published_slug', $path)->exists();
    }
}
