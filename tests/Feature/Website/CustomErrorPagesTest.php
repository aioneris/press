<?php

use App\Enums\MediaVisibility;
use App\Filament\Resources\ErrorPageResource;
use App\Filament\Resources\ErrorPageResource\Pages\ManageErrorPages;
use App\Models\ErrorPage;
use App\Models\Media;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Route::middleware('web')->get('/_test/fail/{status}', fn (int $status) => abort($status));
    config()->set('app.debug', false);
});

test('setting up the site makes every error page with its default text', function () {
    Storage::fake('public');
    $this->seed(DatabaseSeeder::class);

    expect(ErrorPage::query()->orderBy('status')->pluck('status')->all())->toBe([403, 404, 429, 500, 503])
        ->and(ErrorPage::query()->where('status', 404)->sole()->isDefault())->toBeTrue();

    // Seeding again never duplicates or resets them.
    ErrorPage::query()->where('status', 404)->update(['heading' => 'Lost?']);
    $this->seed(DatabaseSeeder::class);

    expect(ErrorPage::query()->count())->toBe(5)
        ->and(ErrorPage::query()->where('status', 404)->value('heading'))->toBe('Lost?');
});

test('opening the list makes any missing page, and they are listed under Components', function () {
    $this->actingAs(cmsUser('administrator'));

    Livewire::test(ManageErrorPages::class)
        ->assertOk()
        ->assertSee(['Page not found', 'Access denied', 'Down for maintenance']);

    expect(ErrorPage::query()->count())->toBe(5)
        ->and(ErrorPageResource::getNavigationGroup())->toBe('Publish');
});

test('the visitor sees the edited text, button and status code', function () {
    ErrorPage::ensureAll();
    ErrorPage::query()->where('status', 404)->update([
        'heading' => 'Nothing here',
        'message' => 'Try the shop instead.',
        'button_label' => 'Visit the shop',
        'button_url' => '/shop',
    ]);

    $this->get('/no/such/page')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page->component('error')
            ->where('status', 404)
            ->where('content.heading', 'Nothing here')
            ->where('content.message', 'Try the shop instead.')
            ->where('content.button_label', 'Visit the shop')
            ->where('content.button_url', '/shop')
            ->where('document_title', fn (string $title) => str_starts_with($title, 'Nothing here')))
        ->assertSee('<meta name="robots" content="noindex, nofollow">', false);
});

test('without saved text the default words are shown, and a page with no button text has no button', function () {
    $this->get('/_test/fail/403')
        ->assertForbidden()
        ->assertInertia(fn (Assert $page) => $page->where('content.heading', 'Access denied')->where('content.button_url', '/'));

    ErrorPage::ensureAll();
    ErrorPage::query()->where('status', 500)->update(['button_label' => null]);

    $this->get('/_test/fail/500')
        ->assertStatus(500)
        ->assertInertia(fn (Assert $page) => $page->where('content.button_label', null)->where('content.button_url', null));
});

test('editors change the text, and can put the default back', function () {
    $this->actingAs(cmsUser('administrator'));
    ErrorPage::ensureAll();
    $page = ErrorPage::query()->where('status', 404)->sole();

    Livewire::test(ManageErrorPages::class)
        ->callAction(TestAction::make('edit')->table($page), [
            'heading' => 'Lost the trail',
            'message' => 'That page has gone.',
            'button_label' => 'Start again',
            'button_url' => '/',
        ])
        ->assertHasNoActionErrors();

    expect($page->refresh()->heading)->toBe('Lost the trail')
        ->and($page->isDefault())->toBeFalse()
        ->and($page->updated_by)->toBe(auth()->id());

    Livewire::test(ManageErrorPages::class)
        ->callAction(TestAction::make('restoreDefaults')->table($page));

    expect($page->refresh()->isDefault())->toBeTrue();
});

test('each page can have its own picture and layout, and only a public picture is shown', function () {
    ErrorPage::ensureAll();
    $picture = Media::factory()->create(['alt_text' => 'A lost hiker']);
    ErrorPage::query()->where('status', 404)->update(['image_id' => $picture->id, 'style' => 'split']);

    $this->get('/no/such/page')
        ->assertNotFound()
        ->assertInertia(fn (Assert $page) => $page->where('content.style', 'split')
            ->where('content.image.id', $picture->id)
            ->where('content.image.alt', 'A lost hiker'));

    // Another page keeps its own: no picture, so the words alone, centred.
    $this->get('/_test/fail/403')
        ->assertInertia(fn (Assert $page) => $page->where('content.image', null)->where('content.style', 'centered'));

    // A private file never gets an address on a public page: the words are shown alone.
    $picture->forceFill(['visibility' => MediaVisibility::Private, 'disk' => 'local'])->save();
    $this->get('/no/such/page/either')
        ->assertInertia(fn (Assert $page) => $page->where('content.image', null)->where('content.style', 'centered'));

    // Deleting the picture from the library leaves the page without one.
    $picture->delete();
    expect(ErrorPage::query()->where('status', 404)->value('image_id'))->toBeNull();
});

test('editors choose a picture and a layout, and putting the default text back keeps them', function () {
    $this->actingAs(cmsUser('administrator'));
    ErrorPage::ensureAll();
    $page = ErrorPage::query()->where('status', 404)->sole();
    $picture = Media::factory()->create();

    Livewire::test(ManageErrorPages::class)
        ->callAction(TestAction::make('edit')->table($page), [
            'heading' => 'Lost the trail',
            'message' => 'That page has gone.',
            'button_label' => 'Start again',
            'button_url' => '/',
            'image_id' => $picture->id,
            'style' => 'cover',
        ])
        ->assertHasNoActionErrors();

    expect($page->refresh())->image_id->toBe($picture->id)->style->toBe('cover')
        ->and($picture->isInUse())->toBeTrue();

    Livewire::test(ManageErrorPages::class)
        ->callAction(TestAction::make('restoreDefaults')->table($page));

    expect($page->refresh())->isDefault()->toBeTrue()->image_id->toBe($picture->id)->style->toBe('cover');
});

test('the button link must be a safe address', function (string $url) {
    $this->actingAs(cmsUser('administrator'));
    ErrorPage::ensureAll();

    Livewire::test(ManageErrorPages::class)
        ->callAction(TestAction::make('edit')->table(ErrorPage::query()->where('status', 404)->sole()), [
            'heading' => 'Lost', 'message' => 'Gone.', 'button_label' => 'Go', 'button_url' => $url,
        ])
        ->assertHasActionErrors(['button_url']);
})->with(['javascript:alert(1)', '//evil.example', 'not a link']);

test('nobody can add or delete an error page, not even a super admin', function () {
    $this->actingAs(cmsUser('admin'));
    ErrorPage::ensureAll();
    $page = ErrorPage::query()->where('status', 404)->sole();

    expect(ErrorPageResource::canCreate())->toBeFalse()
        ->and(ErrorPageResource::canDelete($page))->toBeFalse()
        ->and(ErrorPageResource::canDeleteAny())->toBeFalse();

    Livewire::test(ManageErrorPages::class)
        ->assertActionDoesNotExist('create')
        ->assertActionDoesNotExist(TestAction::make('delete')->table($page));
});

test('only people who edit the design can open error pages', function () {
    $this->actingAs(cmsUser('editor'));

    expect(ErrorPageResource::canViewAny())->toBeFalse();
    Livewire::test(ManageErrorPages::class)->assertForbidden();
});
