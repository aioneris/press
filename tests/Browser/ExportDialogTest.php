<?php

use App\Filament\Pages\ImportExport;
use App\Filament\Pages\SetUp;
use App\Models\Page;
use App\Models\Post;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use Illuminate\Support\Facades\Vite;

/*
| Choosing what to export: lists come and go without the dialog moving
| away from under the cursor.
*/

test('the export dialog stays where it is while parts are ticked', function () {
    Vite::useHotFile(storage_path('framework/testing/no-vite-hot-file'));
    Setting::query()->updateOrCreate(['key' => SetUp::SETTING], ['value' => 'true', 'type' => 'boolean', 'group' => 'siteSettings']);
    publishContent(Page::class, pageInput(['slug' => 'about-us', 'title' => 'About us']));
    publishContent(Post::class, postInput(['slug' => 'hello', 'title' => 'Hello']));
    SubscriptionPlan::create(['slug' => 'gold', 'name' => 'Gold']);
    $this->actingAs(cmsUser('admin'));

    $tick = fn (string $part) => "() => document.querySelector('.fi-modal-window input[value={$part}]').click()";
    $top = "() => Math.round(document.querySelector('.fi-modal-window input[value=posts]').getBoundingClientRect().top)";
    $shown = "() => ['Which pages', 'Which posts', 'Select all', 'Deselect all', 'Include media files'].filter((text) => [...document.querySelectorAll('.fi-modal-window label, .fi-modal-window button, .fi-modal-window .fi-fo-field-label')].some((el) => el.innerText.trim().startsWith(text) && el.offsetParent !== null))";

    $page = visit(ImportExport::getUrl())->wait(1)->click('Create export')->wait(1)->click('Only what I choose')->wait(1);
    $start = $page->script($top);
    expect($page->script($shown))->toBe(['Which pages', 'Select all', 'Include media files']);
    // "Select all" is on the line of the list's name.
    expect($page->script("() => { const field = document.querySelector('.fi-modal-window .cp-scroll-list').closest('.fi-fo-field'); const middle = (el) => { const box = el.getBoundingClientRect(); return box.top + box.height / 2 }; const button = [...field.querySelectorAll('button')].find((el) => el.offsetParent && el.innerText.trim() === 'Select all'); return Math.abs(middle(field.querySelector('.fi-fo-field-label')) - middle(button)) }"))->toBeLessThan(6);

    $page->script($tick('posts'));
    expect($page->wait(1)->script($shown))->toBe(['Which pages', 'Which posts', 'Select all', 'Include media files'])->and($page->script($top))->toBe($start);

    foreach (['posts', 'pages', 'pricing'] as $part) {
        $page->script($tick($part));
    }

    // Only plans and prices: no lists, and no media to ask about.
    expect($page->wait(1)->script($shown))->toBe([])->and($page->script($top))->toBe($start);
});
