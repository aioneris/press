<?php

namespace App\Support;

use Illuminate\Routing\Router;

/**
 * Central registry of URL segments that a page slug may not use, so CMS
 * pages served at /{slug} can never shadow an application route.
 */
final class ReservedSlugs
{
    public function __construct(private readonly Router $router) {}

    /**
     * Whether a slug would shadow the application: for a nested page
     * (docs/installation) its first segment decides.
     */
    public function isReserved(string $slug): bool
    {
        return in_array(strtolower(explode('/', $slug)[0]), $this->all(), true);
    }

    /**
     * Configured slugs plus the first segment of every registered route
     * (ignoring parameter-only routes such as the CMS catch-all).
     *
     * @return list<string>
     */
    public function all(): array
    {
        $fromRoutes = collect($this->router->getRoutes()->getRoutes())
            ->map(fn ($route) => strtolower(explode('/', trim($route->uri(), '/'))[0]))
            ->reject(fn (string $segment) => $segment === '' || str_starts_with($segment, '{'))
            // Without apps, /account is free for a page (see AccountController).
            ->reject(fn (string $segment) => $segment === 'account' && ! Features::apps());

        return collect(config('cms.reserved_slugs', []))
            ->map(fn (string $slug) => strtolower($slug))
            ->merge($fromRoutes)
            ->unique()
            ->values()
            ->all();
    }
}
