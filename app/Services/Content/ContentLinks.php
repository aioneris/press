<?php

namespace App\Services\Content;

use App\Filament\Resources\EntryResource;
use App\Filament\Resources\PageResource;
use App\Filament\Resources\PostResource;
use App\Models\Entry;
use App\Models\Post;
use App\Models\VersionedModel;

/**
 * Where a page, post or entry is on the website and in the admin panel.
 */
final class ContentLinks
{
    /**
     * The path for a slug, such as /blog/hello. Null for an entry whose
     * collection has no address.
     */
    public static function path(VersionedModel $content, ?string $slug): ?string
    {
        return match (true) {
            $content instanceof Post => '/blog/'.$slug,
            $content instanceof Entry => ($path = $content->collection->entryPath($slug)) === null ? null : '/'.$path,
            default => '/'.$slug,
        };
    }

    /**
     * The address of live content.
     */
    public static function live(VersionedModel $content): ?string
    {
        $path = $content->isLive() ? self::path($content, $content->published_slug) : null;

        return $path === null ? null : url($path);
    }

    public static function edit(VersionedModel $content): string
    {
        $resource = match (true) {
            $content instanceof Post => PostResource::class,
            $content instanceof Entry => EntryResource::class,
            default => PageResource::class,
        };

        return $resource::getUrl('edit', ['record' => $content]);
    }

    public static function kind(VersionedModel $content): string
    {
        return match (true) {
            $content instanceof Post => 'Post',
            $content instanceof Entry => $content->collection->singular,
            default => 'Page',
        };
    }
}
