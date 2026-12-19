<?php

use App\Filament\Pages\SetUp;
use App\Models\Entry;
use App\Models\Page;
use Illuminate\Support\Facades\Vite;

/*
| Collection lists in a real browser: two lists on one page, filters, paging
| and the back button.
*/

beforeEach(function () {
    Vite::useHotFile(storage_path('framework/testing/no-vite-hot-file'));
    setSetting(SetUp::SETTING, 'true');
    $homes = propertyCollection();
    $editor = cmsUser('editor');

    foreach ([['Sea View Villa', 25000000, 5, 'lagos'], ['Town Flat', 9000000, 2, 'port-harcourt'], ['Garden House', 14000000, 3, 'lagos']] as [$title, $price, $bedrooms, $city]) {
        publishContent(Entry::class, entryInput($homes, $title, ['price' => $price, 'bedrooms' => $bedrooms, 'city' => $city, 'details' => richText("About {$title}.")], ['excerpt' => "{$title} in short."]), $editor);
    }

    $list = ['collection' => 'properties', 'field_keys' => ['price', 'bedrooms', 'city'], 'search' => true, 'filter_keys' => ['city', 'price'], 'sort_choice' => true, 'paginate' => true, 'count' => 2, 'columns' => 2];
    publishContent(Page::class, pageInput(['title' => 'Homes', 'slug' => 'homes', 'blocks' => [
        ['type' => 'breadcrumbs', 'data' => []],
        ['type' => 'collection_list', 'data' => [...$list, 'heading' => 'For sale'], 'settings' => ['anchor' => 'sale']],
        ['type' => 'collection_list', 'data' => ['collection' => 'properties', 'variant' => 'list', 'heading' => 'All homes', 'sort' => 'title'], 'settings' => ['anchor' => 'all']],
    ]]), $editor);
});

const LIST_TITLES = <<<'JS'
    () => ['sale', 'all'].map((id) => [...document.querySelectorAll(`#${id} article h3`)].map((title) => title.innerText))
JS;

test('visitors filter, page and go back, one list at a time', function () {
    $all = ['Garden House', 'Sea View Villa', 'Town Flat'];
    $page = visit('/homes')->assertNoJavaScriptErrors();
    expect($page->script(LIST_TITLES))->toBe([['Garden House', 'Town Flat'], $all]);

    $page->click('Next →')->wait(2);
    expect($page->script(LIST_TITLES))->toBe([['Sea View Villa'], $all])
        ->and($page->script('() => location.search'))->toBe('?sale_page=2');

    $page->click('← Previous')->wait(1);
    expect($page->script(LIST_TITLES))->toBe([['Garden House', 'Town Flat'], $all]);
    $page->click('Next →')->wait(1);

    // A filter starts again from the first page and leaves the other list alone.
    $page->select('select[name=sale_city]', 'lagos')->wait(1);
    expect($page->script(LIST_TITLES))->toBe([['Garden House', 'Sea View Villa'], $all])
        ->and($page->script('() => location.search'))->not->toContain('page');

    $page->type('input[name=sale_price_min]', '200000')->click('#sale button[type=submit]')->wait(1);
    expect($page->script(LIST_TITLES))->toBe([['Sea View Villa'], $all]);

    $page->script('() => history.back()');
    $page->wait(1);
    expect($page->script(LIST_TITLES))->toBe([['Garden House', 'Sea View Villa'], $all])
        ->and($page->script('() => [document.querySelector("select[name=sale_city]").value, document.querySelector("input[name=sale_price_min]").value]'))->toBe(['lagos', '']);

    $page->click('Clear')->wait(1);
    expect($page->script('() => location.search'))->toBe('');

    $page->click('#all article:first-of-type a')->wait(1)->assertSee('About Garden House.')->assertNoJavaScriptErrors();
});

test('lists and entry pages fit a phone', function () {
    foreach (['/homes', '/directory/properties/sea-view-villa'] as $address) {
        expect(visit($address)->resize(375, 800)->wait(1)->script('() => document.documentElement.scrollWidth - window.innerWidth'))->toBeLessThanOrEqual(0);
    }
});
