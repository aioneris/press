<?php

use App\Enums\MediaVisibility;
use App\Models\User;
use App\Services\Media\MediaLibrary;
use App\Services\Media\MediaUploader;
use App\Services\Website\PublicMedia;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

// Smaller copies of pictures, so phones load pictures the size of their screen.

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    $this->editor = cmsUser('editor');
    $this->uploader = app(MediaUploader::class);
});

function sizedPicture(string $type = 'jpeg', int $width = 2000, int $height = 1000): UploadedFile
{
    $image = imagecreatetruecolor($width, $height);

    if ($type === 'png') {
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
    }

    ob_start();
    $type === 'png' ? imagepng($image) : imagejpeg($image);

    return UploadedFile::fake()->createWithContent("photo.{$type}", (string) ob_get_clean());
}

test('a large public picture gets smaller copies, and pages are offered every size', function () {
    $media = $this->uploader->upload($this->editor, sizedPicture());

    expect($media->widths)->toBe([480, 960, 1600]);

    foreach ([480 => 240, 960 => 480, 1600 => 800] as $width => $height) {
        $path = $media->widthPath($width);
        expect($path)->toEndWith("-{$width}w.jpg");
        Storage::disk('public')->assertExists($path);
        expect(array_slice(getimagesizefromstring(Storage::disk('public')->get($path)), 0, 2))->toBe([$width, $height]);
    }

    $image = app(PublicMedia::class)->image($media->id);
    expect($image['srcset'])->toBe(implode(', ', [
        "/storage/{$media->widthPath(480)} 480w",
        "/storage/{$media->widthPath(960)} 960w",
        "/storage/{$media->widthPath(1600)} 1600w",
        "/storage/{$media->path} 2000w",
    ]))->and($image['url'])->toBe("/storage/{$media->path}");
});

test('only the copies smaller than the picture are made, and a picture with transparency keeps it', function () {
    $media = $this->uploader->upload($this->editor, sizedPicture('png', 1000, 1000));

    expect($media->widths)->toBe([480, 960]);
    $copy = imagecreatefromstring(Storage::disk('public')->get($media->widthPath(480)));
    expect(imagecolorsforindex($copy, imagecolorat($copy, 10, 10))['alpha'])->toBe(127);
});

test('small and private pictures get no copies and no srcset', function () {
    $small = $this->uploader->upload($this->editor, sizedPicture('jpeg', 400, 300));
    $private = $this->uploader->upload($this->editor, sizedPicture(), MediaVisibility::Private);

    expect($small->widths)->toBeNull()->and($small->srcset())->toBeNull()
        ->and($private->widths)->toBeNull()->and($private->srcset())->toBeNull()
        ->and(Storage::disk('local')->allFiles())->toHaveCount(1)
        ->and(app(PublicMedia::class)->image($small->id)['srcset'])->toBeNull();
});

test('deleting a picture deletes its copies too', function () {
    $media = $this->uploader->upload($this->editor, sizedPicture());
    expect(Storage::disk('public')->allFiles())->toHaveCount(4);

    app(MediaLibrary::class)->delete(cmsUser('admin'), $media);

    expect(Storage::disk('public')->allFiles())->toBe([]);
});

test('a member’s picture gets its copies when it is made public', function () {
    $media = $this->uploader->uploadFromMember(User::factory()->create(), sizedPicture());
    expect($media->widths)->toBeNull();

    $this->uploader->release([$media->id]);

    $media->refresh();
    expect($media->visibility)->toBe(MediaVisibility::Public)->and($media->widths)->toBe([480, 960, 1600]);
    Storage::disk('public')->assertExists($media->widthPath(960));
});

test('older pictures get their copies from the command, once, and a missing file does not stop it', function () {
    $old = $this->uploader->upload($this->editor, sizedPicture());
    Storage::disk('public')->delete([$old->widthPath(480), $old->widthPath(960), $old->widthPath(1600)]);
    $old->forceFill(['widths' => null])->save();

    $gone = $this->uploader->upload($this->editor, sizedPicture());
    Storage::disk('public')->delete($gone->filePaths());
    $gone->forceFill(['widths' => null])->save();

    $this->artisan('media:make-sizes')->expectsOutputToContain('Made 3 smaller copies of 1 picture.')->assertSuccessful();
    expect($old->refresh()->widths)->toBe([480, 960, 1600])->and($gone->refresh()->widths)->toBeNull();
    Storage::disk('public')->assertExists($old->widthPath(1600));

    $this->artisan('media:make-sizes')->expectsOutputToContain('Made 0 smaller copies of 0 pictures.')->assertSuccessful();
});
