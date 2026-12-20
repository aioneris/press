<?php

namespace App\Services\Design;

use App\Enums\ContentVisibility;
use App\Models\Category;
use App\Models\Page;
use App\Models\Post;
use App\Services\Website\ContentAccess;
use App\Services\Website\Homepage;
use App\Services\Website\SiteInfo;
use App\Support\Features;
use App\Support\SafeUrl;
use Illuminate\Support\Collection;

/**
 * Turns a design's header, footer and menus into what the public layout
 * renders. Internal links are looked up by ID at render time, so slug
 * changes are followed automatically, and links to content that is not live
 * (or is private) are left out instead of producing broken navigation.
 */
class Navigation
{
    /** @var Collection<int, Page> */
    private Collection $pages;

    /** @var Collection<int, Post> */
    private Collection $posts;

    /** @var Collection<int, Category> */
    private Collection $categories;

    public function __construct(private readonly Homepage $homepage, private readonly SiteInfo $site) {}

    /**
     * @param  array<string, mixed>  $design
     * @return array<string, mixed>
     */
    public function resolve(array $design): array
    {
        $this->load($design['menus']);
        $menus = collect($design['menus'])->keyBy('id');
        $menu = fn (?string $id) => $id !== null && $menus->has($id) ? $this->items($menus[$id]['items']) : [];
        $header = $design['header'];
        $footer = $design['footer'];
        $registration = Features::enabled(Features::REGISTRATION);

        $columns = [];

        foreach ($footer['columns'] as $column) {
            $items = $menu($column['menu']);

            if ($items !== [] || filled($column['heading'])) {
                $columns[] = ['heading' => $column['heading'] ?? ($menus[$column['menu']]['name'] ?? null), 'items' => $items];
            }
        }

        return [
            'header' => [
                'layout' => $header['layout'],
                'sticky' => $header['sticky'],
                'menu' => $menu($header['menu']),
                'announcement' => $header['announcement']['enabled'] ? [
                    'text' => $header['announcement']['text'],
                    'link' => $this->cta($header['announcement']['link_label'], $header['announcement']['url']),
                ] : null,
                'primary_cta' => $this->cta($header['primary_cta']['label'], $header['primary_cta']['url']),
                'secondary_cta' => $this->cta($header['secondary_cta']['label'], $header['secondary_cta']['url']),
                'show_login' => $header['show_login'] && Features::memberAccounts(),
                'show_register' => $header['show_register'] && $registration,
                'show_theme_toggle' => $header['show_theme_toggle'],
                'show_search' => $header['show_search'],
                'mobile_navigation' => $header['mobile_navigation'],
            ],
            'footer' => [
                'columns' => $columns,
                'show_logo' => $footer['show_logo'],
                'description' => $footer['description'] ?? ($this->site->description() ?: null),
                'contact' => array_filter($footer['contact']),
                'social' => array_values(array_filter($footer['social'], fn ($link) => SafeUrl::isSafe($link['url']))),
                'copyright' => $footer['copyright'] === null ? null : strtr($footer['copyright'], ['{year}' => now()->format('Y'), '{site}' => $this->site->name()]),
                'legal' => $menu($footer['legal_menu']),
                'show_powered_by' => $footer['show_powered_by'],
                'source_url' => $footer['show_source_link'] ? $this->site->sourceUrl() : null,
            ],
            'docs' => ['menu' => $menu($design['docs']['menu'] ?? null)],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array{label: string, url: string, new_tab: bool, children: list<array{label: string, url: string, new_tab: bool}>}>
     */
    private function items(array $items): array
    {
        $result = [];

        foreach ($items as $item) {
            $link = $this->link($item);
            $children = [];

            foreach ($item['children'] ?? [] as $child) {
                if ($childLink = $this->link($child)) {
                    $children[] = $childLink;
                }
            }

            // A parent whose destination is gone still groups its children.
            if ($link === null && $children !== [] && filled($item['label'])) {
                $link = ['label' => $item['label'], 'url' => '', 'new_tab' => false];
            }

            if ($link !== null) {
                $result[] = [...$link, 'children' => $children];
            }
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array{label: string, url: string, new_tab: bool}|null
     */
    private function link(array $item): ?array
    {
        $label = $item['label'];
        $target = $item['target'];

        [$url, $title] = match ($item['type']) {
            'page' => $this->pageLink($target),
            'post' => ($post = $this->posts->get($target)) && Features::enabled(Features::BLOG)
                ? [route('blog.show', $post->published_slug, false), $post->publishedVersion?->get('title')]
                : [null, null],
            'category' => ($category = $this->categories->get($target)) && Features::enabled(Features::BLOG)
                ? [route('blog.category', $category->slug, false), $category->name]
                : [null, null],
            'blog' => Features::enabled(Features::BLOG) ? [route('blog.index', [], false), null] : [null, null],
            'url' => [SafeUrl::isSafe($item['url']) ? $item['url'] : null, null],
            'anchor' => $target === null ? ['#'.$item['anchor'], null] : [($p = $this->pageLink($target)[0]) ? $p.'#'.$item['anchor'] : null, null],
            default => [null, null],
        };

        $label = $label ?? $title;

        if ($url === null || blank($label)) {
            return null;
        }

        return ['label' => (string) $label, 'url' => (string) $url, 'new_tab' => (bool) $item['new_tab']];
    }

    /**
     * @return array{0: string|null, 1: string|null}
     */
    private function pageLink(?int $id): array
    {
        $page = $id === null ? null : $this->pages->get($id);

        if ($page === null) {
            return [null, null];
        }

        return [$this->homepage->isHomepage($page) ? '/' : '/'.$page->published_slug, $page->publishedVersion?->get('title')];
    }

    /**
     * @return array{label: string, url: string}|null
     */
    private function cta(?string $label, ?string $url): ?array
    {
        return filled($label) && filled($url) && SafeUrl::isSafe($url) ? ['label' => (string) $label, 'url' => (string) $url] : null;
    }

    /**
     * One query per kind of destination for all menus.
     *
     * @param  list<array<string, mixed>>  $menus
     */
    private function load(array $menus): void
    {
        $ids = ['page' => [], 'post' => [], 'category' => []];

        foreach ($menus as $menu) {
            foreach ($menu['items'] as $item) {
                foreach ([$item, ...($item['children'] ?? [])] as $entry) {
                    $type = $entry['type'] === 'anchor' ? 'page' : $entry['type'];

                    if (isset($ids[$type]) && $entry['target'] !== null) {
                        $ids[$type][] = $entry['target'];
                    }
                }
            }
        }

        $visible = [ContentVisibility::Public->value, ContentVisibility::Unlisted->value, ContentVisibility::Password->value, ContentVisibility::Members->value];
        $user = request()->user();
        // Screens of the app are in the menu of people who can open them, and nobody else's.
        $screens = $user !== null && Features::apps() ? [ContentVisibility::SignedIn->value] : [];

        $this->pages = $ids['page'] === [] ? collect() : Page::query()->live()->with('publishedVersion')
            ->whereIn('id', array_unique($ids['page']))->whereIn('published_visibility', [...$visible, ...$screens])->get()
            ->filter(fn (Page $page) => $page->published_visibility !== ContentVisibility::SignedIn
                || ($user !== null && $page->publishedVersion !== null && app(ContentAccess::class)->appAccess($user, $page, $page->publishedVersion) === ContentAccess::ALLOWED))
            ->keyBy('id');
        $this->posts = $ids['post'] === [] ? collect() : Post::query()->live()->with('publishedVersion')
            ->whereIn('id', array_unique($ids['post']))->whereIn('published_visibility', $visible)->get()->keyBy('id');
        $this->categories = $ids['category'] === [] ? collect() : Category::query()->whereIn('id', array_unique($ids['category']))->get()->keyBy('id');
    }
}
