<?php

namespace App\Services\Website;

use App\Models\Page;
use App\Support\Features;

/**
 * The trail above an address: "docs/install/linux" has the pages "docs"
 * and "docs/install" above it, where they exist and are public.
 */
class Breadcrumbs
{
    /**
     * @return list<array{name: string, url: string|null}> The current page last, without a link. Empty on the homepage.
     */
    public function trail(string $path, string $title, ?string $home = null): array
    {
        $path = trim($path, '/');

        if ($path === '') {
            return [];
        }

        $segments = explode('/', $path);
        $above = [];

        for ($i = 1; $i < count($segments); $i++) {
            $above[] = implode('/', array_slice($segments, 0, $i));
        }

        $pages = $above === [] ? collect() : Page::query()->listed()->with('publishedVersion')->whereIn('published_slug', $above)->get()->keyBy('published_slug');
        $trail = [['name' => $home ?: __('Home'), 'url' => '/']];

        foreach ($above as $slug) {
            if ($slug === 'blog' && Features::module('blog')) {
                $trail[] = ['name' => __('Blog'), 'url' => '/blog'];
            } elseif ($page = $pages->get($slug)) {
                $trail[] = ['name' => (string) $page->publishedVersion?->get('title'), 'url' => '/'.$slug];
            }
        }

        return [...$trail, ['name' => $title, 'url' => null]];
    }
}
