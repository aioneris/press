<?php

use App\Filament\Resources\ErrorPageResource;
use App\Models\ErrorPage;
use App\Models\Media;
use Illuminate\Support\Facades\Vite;

test('the error editor fits the viewport with a picture selected', function () {
    Vite::useHotFile(storage_path('framework/testing/no-vite-hot-file'));
    $this->actingAs(cmsUser('administrator'));
    ErrorPage::ensureAll();
    $picture = Media::factory()->create(['alt_text' => 'Abstract artwork in blue and violet tones']);
    ErrorPage::where('status', 404)->update(['image_id' => $picture->id]);

    $page = visit(ErrorPageResource::getUrl(panel: 'admin'))->resize(1280, 720);
    $page->click('tr:has-text("404") button:has-text("Edit")')->assertSee('Behind text');
    foreach ([[1280, 720], [768, 1024], [390, 844], [375, 667], [320, 568], [844, 390], [667, 375]] as [$width, $height]) {
        $page->resize($width, $height)->wait(0.35);
        $bounds = $page->script(<<<'JS'
            () => {
                const modal = document.querySelector('.cp-error-editor');
                const box = modal.getBoundingClientRect();
                return [box.top, box.bottom, box.width, modal.scrollWidth, modal.clientWidth];
            }
            JS);
        expect($bounds[0])->toBeGreaterThanOrEqual(0)
            ->and($bounds[1])->toBeLessThanOrEqual($height)
            ->and($bounds[2])->toBeLessThanOrEqual($width)
            ->and($bounds[3])->toBeLessThanOrEqual($bounds[4]);
    }
});

test('the public error layout fits a picture and the return link without scrolling', function (string $style) {
    Vite::useHotFile(storage_path('framework/testing/no-vite-hot-file'));
    config()->set('app.debug', false);
    ErrorPage::ensureAll();
    $picture = Media::factory()->create(['alt_text' => 'Blue artwork', 'width' => 1800, 'height' => 2800]);
    ErrorPage::where('status', 404)->update(['image_id' => $picture->id, 'style' => $style]);

    $page = visit('/missing/layout-test')->assertVisible('#main img')->assertVisible('#main a');
    // Media factories create metadata only. Load a portrait fixture in the browser.
    $page->script(<<<'JS'
        async () => {
            const image = document.querySelector('#main img');
            image.removeAttribute('srcset');
            image.src = 'data:image/svg+xml,' + encodeURIComponent('<svg xmlns="http://www.w3.org/2000/svg" width="1800" height="2800"><rect width="100%" height="100%" fill="blue"/></svg>');
            await image.decode();
        }
        JS);
    foreach ([[1280, 720], [390, 844], [320, 568], [667, 375]] as [$width, $height]) {
        $page->resize($width, $height)->wait(0.15);
        $bounds = $page->script(<<<'JS'
            () => {
                const picture = document.querySelector('#main img').getBoundingClientRect();
                const link = document.querySelector('#main a').getBoundingClientRect();
                return [document.documentElement.scrollHeight, document.documentElement.scrollWidth, picture.height, link.bottom];
            }
            JS);
        expect($bounds[0])->toBeLessThanOrEqual($height)
            ->and($bounds[1])->toBeLessThanOrEqual($width)
            ->and($bounds[2])->toBeGreaterThan(0)
            ->and($bounds[3])->toBeLessThanOrEqual($height);
    }
})->with(['centered', 'split', 'cover']);
