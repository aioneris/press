<?php

use App\Enums\MediaVisibility;
use App\Filament\Resources\CategoryResource;
use App\Filament\Resources\CategoryResource\Pages\ManageCategories;
use App\Filament\Resources\MediaResource;
use App\Filament\Resources\MediaResource\Pages\ManageMedia;
use App\Models\Category;
use App\Models\Media;
use App\Models\Page;
use App\Services\Content\ContentDraftService;
use App\Services\Media\MediaUploader;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->editor = cmsUser('editor');
    $this->actingAs($this->editor);
});

function adminPng(string $name = 'photo.png'): UploadedFile
{
    $image = imagecreatetruecolor(40, 30);
    ob_start();
    imagepng($image);

    return UploadedFile::fake()->createWithContent($name, (string) ob_get_clean());
}

test('the media library lists uploads', function () {
    $media = app(MediaUploader::class)->upload($this->editor, adminPng(), MediaVisibility::Public, 'A photo');

    $this->get(MediaResource::getUrl('index'))->assertOk();

    // The picture itself, at a full address: the table shows nothing for "/storage/...".
    Livewire::test(ManageMedia::class)->assertCanSeeTableRecords([$media])->assertSeeHtml('src="'.url($media->url()).'"');
});

test('files are uploaded through the uploader and bad files are reported', function () {
    Livewire::test(ManageMedia::class)
        ->callAction('upload', [
            'files' => [adminPng('one.png'), UploadedFile::fake()->createWithContent('two.png', 'not an image')],
            'visibility' => 'public',
            'alt_text' => 'Team photo',
        ])
        ->assertHasNoActionErrors()
        ->assertNotified('Some files were rejected');

    expect(Media::count())->toBe(1)
        ->and(Media::first()->alt_text)->toBe('Team photo');
});

test('media in use cannot be deleted', function () {
    $media = app(MediaUploader::class)->upload($this->editor, adminPng(), MediaVisibility::Public, 'A photo');
    app(ContentDraftService::class)->create($this->editor, Page::class, pageInput(['featured_image_id' => $media->id]));

    Livewire::test(ManageMedia::class)->assertTableActionDisabled('delete', $media);

    $unused = app(MediaUploader::class)->upload($this->editor, adminPng('free.png'), MediaVisibility::Public, 'Free');

    Livewire::test(ManageMedia::class)->callTableAction('delete', $unused);

    expect(Media::find($unused->id))->toBeNull();
});

test('alt text can be edited', function () {
    $media = app(MediaUploader::class)->upload($this->editor, adminPng(), MediaVisibility::Public, 'Old');

    Livewire::test(ManageMedia::class)
        ->callTableAction('details', $media, ['alt_text' => 'New description', 'caption' => 'Caption'])
        ->assertHasNoTableActionErrors();

    expect($media->fresh()->alt_text)->toBe('New description');
});

test('categories can be managed', function () {
    $this->get(CategoryResource::getUrl('index'))->assertOk();

    Livewire::test(ManageCategories::class)
        ->callAction('create', ['name' => 'Product news', 'slug' => 'product-news'])
        ->assertHasNoActionErrors();

    expect(Category::where('slug', 'product-news')->exists())->toBeTrue();

    Livewire::test(ManageCategories::class)
        ->callAction('create', ['name' => 'Again', 'slug' => 'product-news'])
        ->assertHasActionErrors(['slug']);
});

test('authors can list categories but not change them', function () {
    $this->actingAs(cmsUser('author'));
    $category = Category::create(['name' => 'News', 'slug' => 'news']);

    $this->get(CategoryResource::getUrl('index'))->assertOk();

    Livewire::test(ManageCategories::class)
        ->assertActionHidden('create')
        ->assertTableActionHidden('edit', $category)
        ->assertTableActionHidden('delete', $category);
});
