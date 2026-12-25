<?php

use App\Http\Middleware\HandleInertiaRequests;
use App\Support\Features;
use Illuminate\Support\Facades\File;
use Inertia\Testing\AssertableInertia as Assert;
use Tighten\Ziggy\Ziggy;

// Pages send the browser only the routes the front end calls (config/ziggy.php).

test('every route the front end calls by name is in the list pages send', function () {
    $called = [];

    foreach (File::allFiles(resource_path('js')) as $file) {
        preg_match_all('/\broute\(\s*([\'"`])([^\'"`]+)\1/', $file->getContents(), $matches);
        array_push($called, ...$matches[2]);
    }

    $called = array_unique(array_merge(...array_map(
        fn (string $name): array => str_contains($name, '${provider}')
            ? array_map(fn (string $provider): string => str_replace('${provider}', $provider, $name), Features::SOCIAL_PROVIDERS)
            : [$name],
        $called,
    )));

    expect($called)->not->toBeEmpty()
        ->and(array_diff($called, array_keys((new Ziggy)->toArray()['routes'])))->toBe([]);
});

test('the admin and internal routes are not sent to visitors', function () {
    $routes = array_keys((new Ziggy)->toArray()['routes']);

    expect($routes)->not->toContain('filament.admin.auth.login')
        ->and(array_filter($routes, fn (string $name): bool => str_starts_with($name, 'filament.') || str_starts_with($name, 'livewire') || str_starts_with($name, 'press-ai.')))->toBe([]);
});

test('a visit within the site is sent without the route list, which a full page load has', function () {
    // In this order: Inertia keeps what was shared for the rest of a test, unlike between real requests.
    $version = app(HandleInertiaRequests::class)->version(request());
    $this->get('/', ['X-Inertia' => 'true', 'X-Inertia-Version' => (string) $version])
        ->assertOk()
        ->assertJsonMissingPath('props.ziggy')
        ->assertJsonPath('props.auth.user', null);

    $this->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->has('ziggy.routes.home')->etc());
});
