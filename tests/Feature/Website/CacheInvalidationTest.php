<?php

use App\Models\Media;
use App\Models\Redirect;
use App\Models\Setting;
use App\Services\Website\PublicCache;
use App\Services\Website\Redirects;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

test('a redirect table cached by another request during a save is cleared once the save commits', function () {
    DB::transaction(function () {
        Redirect::query()->create(['source_path' => '/old', 'destination' => '/new', 'status_code' => 301, 'is_enabled' => true]);

        // Another visitor's request caches the table before this transaction commits.
        Cache::forever(Redirects::CACHE, []);
    });

    expect(app(Redirects::class)->find('/old'))->toMatchArray(['destination' => '/new', 'status' => 301]);
});

test('a setting cached by another request during a save is cleared once the save commits', function () {
    setSetting('site.name', 'Old name');
    expect(Setting::getValue('site.name'))->toBe('Old name');

    DB::transaction(function () {
        setSetting('site.name', 'New name');

        // Another visitor's request caches every setting before this transaction commits.
        Cache::put(Setting::CACHE_KEY, ['site.name' => encrypt('Old name', false)], 3600);
    });

    expect(Setting::getValue('site.name'))->toBe('New name');
});

test('changing a media item starts a new website cache version', function () {
    $cache = app(PublicCache::class);
    $before = $cache->version();

    $media = Media::factory()->create();
    expect($cache->version())->not->toBe($before);

    $middle = $cache->version();
    $media->forceFill(['filename' => 'renamed.jpg'])->save();

    expect($cache->version())->not->toBe($middle);
});
