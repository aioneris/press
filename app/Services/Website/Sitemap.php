<?php

namespace App\Services\Website;

use App\Models\Category;
use App\Models\ContentVersion;
use App\Models\Entry;
use App\Models\Page;
use App\Models\Post;
use App\Models\Tag;
use App\Services\Content\ContentLinks;
use App\Support\Features;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use XMLWriter;

/**
 * /sitemap.xml: only canonical, live, public and indexable addresses. Drafts,
 * unlisted, private, password and members-only content, plan-locked content,
 * pages hidden from search engines and pages whose canonical address is
 * elsewhere are left out.
 */
class Sitemap
{
    /** The most addresses one sitemap file may hold. */
    public const MAX_URLS = 50000;

    public function __construct(
        private readonly Homepage $homepage,
        private readonly PublicCache $cache,
    ) {}

    public function xml(): string
    {
        return $this->cache->remember('sitemap', function (): string {
            $xml = new XMLWriter;
            $xml->openMemory();
            $xml->startDocument('1.0', 'UTF-8');
            $xml->startElement('urlset');
            $xml->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');

            foreach (array_slice($this->entries(), 0, self::MAX_URLS) as $entry) {
                $xml->startElement('url');
                $xml->writeElement('loc', $entry['loc']);

                if ($entry['lastmod'] !== null) {
                    $xml->writeElement('lastmod', $entry['lastmod']->toAtomString());
                }

                $xml->endElement();
            }

            $xml->endElement();
            $xml->endDocument();

            return $xml->outputMemory();
        });
    }

    /**
     * @return list<array{loc: string, lastmod: Carbon|null}>
     */
    public function entries(): array
    {
        $home = $this->homepage->page();
        $entries = [['loc' => url('/'), 'lastmod' => $home?->published_at]];

        foreach ($this->listed(Page::query()) as $page) {
            if ($page->is($home)) {
                continue;
            }

            if ($this->indexable($page->publishedVersion, $url = url('/'.$page->published_slug))) {
                $entries[] = ['loc' => $url, 'lastmod' => $page->published_at];
            }
        }

        if (Features::module('collections')) {
            foreach ($this->listed(Entry::query()->with('collection')->whereHas('collection', fn (Builder $q) => $q->whereNotNull('path'))) as $entry) {
                if ($this->indexable($entry->publishedVersion, $url = (string) ContentLinks::live($entry))) {
                    $entries[] = ['loc' => $url, 'lastmod' => $entry->published_at];
                }
            }
        }

        if (! Features::module('blog')) {
            return $entries;
        }

        $posts = [];

        foreach ($this->listed(Post::query()->orderByDesc('first_published_at')) as $post) {
            if ($this->indexable($post->publishedVersion, $url = route('blog.show', ['slug' => $post->published_slug]))) {
                $posts[] = ['loc' => $url, 'lastmod' => $post->published_at];
            }
        }

        $entries[] = ['loc' => route('blog.index'), 'lastmod' => $posts[0]['lastmod'] ?? null];

        $listedPosts = Post::query()->listed()->select('id');

        foreach ([Category::class => 'blog.category', Tag::class => 'blog.tag'] as $model => $route) {
            $model::query()
                ->whereHas('posts', fn (Builder $q) => $q->whereIn('posts.id', $listedPosts))
                ->orderBy('slug')
                ->pluck('slug')
                ->each(function (string $slug) use (&$entries, $route): void {
                    $entries[] = ['loc' => route($route, ['slug' => $slug]), 'lastmod' => null];
                });
        }

        return [...$entries, ...$posts];
    }

    /**
     * @template T of Page|Post|Entry
     *
     * @param  Builder<T>  $query
     * @return iterable<T>
     */
    private function listed(Builder $query): iterable
    {
        return $query->listed()->whereNotNull('published_slug')->with('publishedVersion')->lazy(200);
    }

    private function indexable(?ContentVersion $version, string $url): bool
    {
        $seo = (array) $version?->get('seo', []);
        $canonical = $seo['canonical_url'] ?? null;

        return $version !== null
            && ! ($seo['noindex'] ?? false)
            && (blank($canonical) || rtrim((string) $canonical, '/') === rtrim($url, '/'));
    }
}
