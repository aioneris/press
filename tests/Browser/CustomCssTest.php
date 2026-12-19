<?php

use App\Filament\Pages\SetUp;
use App\Models\Page;
use App\Models\Setting;
use App\Services\Design\DesignDocument;
use App\Services\Design\SiteDesignService;
use Illuminate\Support\Facades\Vite;

/*
| Custom CSS that fetches files, switched by resources/js/lib/custom-css.ts.
*/

const CSS_STATE = <<<'JS'
    () => ({
        media: document.querySelector('#site-custom-css-full')?.media,
        colour: getComputedStyle(document.body).outlineColor,
        image: getComputedStyle(document.body).backgroundImage.includes('probe.png'),
        data: document.querySelector('#app').hasAttribute('data-page'),
    })
JS;

beforeEach(function () {
    Vite::useHotFile(storage_path('framework/testing/no-vite-hot-file'));
    Setting::query()->updateOrCreate(['key' => SetUp::SETTING], ['value' => 'true', 'type' => 'boolean', 'group' => 'siteSettings']);

    $admin = cmsUser('admin');
    $design = app(SiteDesignService::class);
    $css = 'body { outline-color: rgb(1, 2, 3); background-image: url(/probe.png) !important; }';
    $design->saveDraft($admin, [...DesignDocument::defaults(), 'custom_css' => ['website' => $css, 'admin' => null]], $design->state()->lock_version);
    $design->publish($admin, $design->state()->lock_version);
});

test('files in custom css load only where there is nothing to type', function () {
    publishContent(Page::class, pageInput(['slug' => 'about-us']));

    $plain = visit('/about-us')->wait(1);
    expect($plain->script(CSS_STATE))->toBe(['media' => 'all', 'colour' => 'rgb(1, 2, 3)', 'image' => true, 'data' => false]);

    // A field that appears later takes them away before anything is typed.
    $plain->script("() => { document.body.append(document.createElement('input')); }");
    expect($plain->wait(1)->script(CSS_STATE))->toMatchArray(['media' => 'not all', 'image' => false]);

    foreach (['/login', '/search'] as $address) {
        expect(visit($address)->wait(1)->script(CSS_STATE))->toMatchArray(['media' => 'not all', 'colour' => 'rgb(1, 2, 3)', 'image' => false]);
    }
});
