<?php

namespace App\Services\Website;

use App\Enums\PageTemplate;
use App\Models\Category;
use App\Models\ContentVersion;
use App\Models\Page;
use App\Models\Post;
use App\Models\Tag;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Public data contracts for pages and posts. Only fields meant for
 * visitors leave the server: never password hashes, editor notes, author
 * e-mail addresses or administrative state.
 *
 * Keep the shapes in sync with resources/js/types/website.ts.
 */
class ContentPresenter
{
    public function __construct(
        private readonly BlockPresenter $blocks,
        private readonly PublicMedia $media,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function page(Page $page, ContentVersion $version): array
    {
        $template = PageTemplate::tryFrom((string) $version->get('template')) ?? PageTemplate::Default;
        $source = $version->get('blocks', []);
        $blocks = $this->blocks->present($source, [
            'page_id' => $page->getKey(), 'version_id' => $version->getKey(),
            'path' => app(Homepage::class)->isHomepage($page) ? '' : (string) $version->get('slug'), 'title' => (string) $version->get('title'),
        ]);

        return [
            'id' => $page->getKey(),
            'title' => (string) $version->get('title'),
            'url' => $this->pageUrl($page, $version),
            'template' => $template->value,
            'show_header' => (bool) $version->get('show_header', true),
            'show_footer' => (bool) $version->get('show_footer', true),
            'featured_image' => $this->media->image($version->get('featured_image_id')),
            'blocks' => $blocks,
            // The Documentation layout lists the page's headings beside the text.
            'toc' => $template === PageTemplate::Docs
                ? array_values(array_filter($this->blocks->headings(), fn (array $heading) => $heading['level'] <= 3))
                : [],
            ...$this->cssHooks('page', $page->getKey(), $version),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function post(Post $post, ContentVersion $version): array
    {
        $blocks = $this->blocks->present($version->get('blocks', []), [
            'post_id' => $post->getKey(), 'version_id' => $version->getKey(),
            'path' => 'blog/'.$version->get('slug'), 'title' => (string) $version->get('title'),
        ]);

        return [
            ...$this->postSummary($post, $version),
            'blocks' => $blocks,
            'toc' => $version->get('toc_enabled') ? $this->blocks->headings() : [],
            ...$this->cssHooks('post', $post->getKey(), $version),
        ];
    }

    /**
     * The HTML id (the editor's own, or "page-12") and CSS classes for the
     * element that wraps the whole page, for the site's custom CSS.
     *
     * @return array{css_id: string, css_class: string|null}
     */
    private function cssHooks(string $kind, mixed $key, ContentVersion $version): array
    {
        $id = $version->get('css_id');
        $class = $version->get('css_class');

        return [
            'css_id' => is_string($id) && $id !== '' ? $id : "{$kind}-{$key}",
            'css_class' => is_string($class) && $class !== '' ? $class : null,
        ];
    }

    /**
     * Listing data for a post: no blocks.
     *
     * @return array<string, mixed>
     */
    public function postSummary(Post $post, ?ContentVersion $version = null): array
    {
        $version ??= $post->publishedVersion;
        $published = $post->first_published_at ?? $post->published_at;
        $updated = $post->published_at;

        return [
            'id' => $post->getKey(),
            'title' => (string) $version?->get('title'),
            'slug' => (string) $version?->get('slug'),
            'url' => route('blog.show', ['slug' => (string) $version?->get('slug')]),
            'excerpt' => $version?->get('excerpt'),
            'featured' => (bool) $version?->get('featured', false),
            'featured_image' => $this->media->image($version?->get('featured_image_id')),
            'reading_time_minutes' => (int) $version?->get('reading_time_minutes', 1),
            'published_at' => $published?->toIso8601String(),
            'updated_at' => $updated && $published && $updated->gt($published->copy()->addDay()) ? $updated->toIso8601String() : null,
            'author' => $this->author($post->relationLoaded('author') ? $post->author : null),
            'categories' => $this->terms($post->relationLoaded('categories') ? $post->categories : collect(), 'blog.category'),
            'tags' => $this->terms($post->relationLoaded('tags') ? $post->tags : collect(), 'blog.tag'),
        ];
    }

    /**
     * @param  iterable<Post>  $posts
     * @return list<array<string, mixed>>
     */
    public function postSummaries(iterable $posts): array
    {
        $posts = collect($posts);

        $this->media->load($posts->map(fn (Post $post) => $post->publishedVersion?->get('featured_image_id'))->all());

        return $posts->map(fn (Post $post) => $this->postSummary($post))->values()->all();
    }

    public function imageUrl(mixed $mediaId): ?string
    {
        return $this->media->image($mediaId)['url'] ?? null;
    }

    public function pageUrl(Page $page, ContentVersion $version): string
    {
        return app(Homepage::class)->isHomepage($page) ? url('/') : url('/'.$version->get('slug'));
    }

    /**
     * @return array{name: string}|null
     */
    private function author(?User $author): ?array
    {
        return $author ? ['name' => $author->name] : null;
    }

    /**
     * @param  Collection<int, Category|Tag>  $terms
     * @return list<array{name: string, slug: string, url: string}>
     */
    private function terms(Collection $terms, string $route): array
    {
        return $terms->map(fn (Category|Tag $term) => [
            'name' => $term->name,
            'slug' => $term->slug,
            'url' => route($route, ['slug' => $term->slug]),
        ])->values()->all();
    }
}
