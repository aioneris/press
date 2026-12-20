<?php

use App\Filament\Pages\ImportExport;
use App\Filament\Pages\SetUp;
use App\Jobs\ExportWebsite;
use App\Models\Page;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Vite;

/*
| The search of the documentation, by keyboard and on a phone.
*/

beforeEach(function () {
    Vite::useHotFile(storage_path('framework/testing/no-vite-hot-file'));
    setSetting(SetUp::SETTING, 'true');
    Storage::fake('local');
    $editor = cmsUser('editor');

    foreach (['install' => ['Installing Press', 'Run composer first.'], 'themes' => ['Themes', 'Choose a theme after installing.'], 'blocks' => ['Blocks', 'Pages are made of blocks.']] as $slug => [$title, $text]) {
        publishContent(Page::class, pageInput(['title' => $title, 'slug' => "docs/{$slug}", 'template' => 'docs', 'blocks' => [['type' => 'rich_text', 'data' => ['content' => richText($text)]]]]), $editor);
    }
});

test('a page is found and opened with the keyboard', function () {
    $page = visit('/docs/blocks')->resize(1280, 800)->assertNoJavaScriptErrors();
    $page->script("window.dispatchEvent(new KeyboardEvent('keydown', { key: 'k', ctrlKey: true }))");
    $page->assertVisible('[open]')->type('[role="combobox"]', 'install')->assertSee('Installing Press')->assertSee('Themes');
    expect($page->script("document.querySelectorAll('[open]').length"))->toBe(1)
        ->and($page->script("document.querySelectorAll('dialog [role=option]').length"))->toBe(2);
    $page->screenshot(filename: 'docs-search-desktop');

    $page->keys('[role="combobox"]', 'Enter')->assertPathIs('/docs/install')->assertMissing('[open]')->assertNoJavaScriptErrors();
});

test('it fits a phone, closes with Escape and says when nothing is found', function () {
    $page = visit('/docs/blocks')->resize(375, 700);
    $page->click('main button[aria-haspopup]')->assertVisible('[open]')->type('[role="combobox"]', 'zebra');
    $page->assertVisible('[open]')->wait(1);
    $page->screenshot(filename: 'docs-search-phone');
    expect($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue()
        ->and($page->script("document.querySelectorAll('dialog [role=option]').length"))->toBe(0);
    $page->keys('[role="combobox"]', 'Escape')->assertMissing('[open]')->assertNoJavaScriptErrors();
});

test('exports that wait are shown', function () {
    $admin = cmsUser('admin');
    $this->actingAs($admin);
    config(['queue.default' => 'database']);
    ExportWebsite::begin($admin, false, null);
    ExportWebsite::begin($admin, false, ['design' => true]);

    $page = visit(ImportExport::getUrl(panel: 'admin'))->resize(1280, 900)->assertSee('Waiting to start')->assertSee('Exports may not get made')->assertNoJavaScriptErrors();
    $page->screenshot(filename: 'exports-waiting');
    $page->resize(375, 800)->screenshot(filename: 'exports-waiting-phone');
    expect($page->script('document.documentElement.scrollWidth <= window.innerWidth'))->toBeTrue();
});
