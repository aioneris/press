<?php

use App\Models\Media;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('public');
    Storage::disk('public')->put('demo/press-site/used.png', 'png');
    Storage::disk('public')->put('demo/press-site/used-480w.png', 'png');
    Storage::disk('public')->put('demo/press-site/left-behind.png', 'png');
    Storage::disk('public')->put('demo/starter/left-behind.jpg', 'jpg');
    Storage::disk('public')->put('uploads/own.jpg', 'jpg');
    Media::factory()->create(['disk' => 'public', 'path' => 'demo/press-site/used.png', 'extension' => 'png', 'widths' => [480]]);
});

test('sample pictures no media item uses are deleted', function () {
    $this->artisan('press:prune-demo-media')->expectsOutputToContain('Deleted 2 unused sample pictures.')->assertSuccessful();

    $disk = Storage::disk('public');
    expect($disk->exists('demo/press-site/used.png'))->toBeTrue()
        // With its smaller copy.
        ->and($disk->exists('demo/press-site/used-480w.png'))->toBeTrue()
        ->and($disk->exists('demo/press-site/left-behind.png'))->toBeFalse()
        ->and($disk->exists('demo/starter'))->toBeFalse()
        // Only demo/ is looked at: the site's own uploads stay.
        ->and($disk->exists('uploads/own.jpg'))->toBeTrue();
});

test('a dry run only lists them', function () {
    $this->artisan('press:prune-demo-media --dry-run')
        ->expectsOutputToContain('demo/starter/left-behind.jpg')
        ->expectsOutputToContain('2 unused sample pictures (nothing deleted).')
        ->assertSuccessful();

    expect(Storage::disk('public')->exists('demo/starter/left-behind.jpg'))->toBeTrue();
});
