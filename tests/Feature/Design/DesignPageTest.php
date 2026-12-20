<?php

use App\Filament\Pages\Design;
use App\Filament\Pages\ThemePresets as ThemePresetsPage;
use App\Models\DesignPreviewToken;
use App\Models\DesignVersion;
use App\Services\Design\DesignDocument;
use App\Services\Design\SiteDesignService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Facades\Cache;
use Livewire\Livewire;
use Spatie\Permission\Models\Role;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->admin = cmsUser('administrator');
    $this->actingAs($this->admin);
});

test('administrators and super admins can open the design page', function (string $role) {
    $this->actingAs(cmsUser($role))->get('/admin/design')->assertOk()->assertSee('Version history');
})->with(['administrator', 'admin']);

test('editors and authors cannot open the design page', function (string $role) {
    $this->actingAs(cmsUser($role))->get('/admin/design')->assertForbidden();
})->with(['editor', 'author']);

test('saving a draft and publishing it from the page', function () {
    Livewire::test(Design::class)
        ->set('data.header.layout', 'split')
        ->call('saveDraft')
        ->assertHasNoErrors();

    $design = app(SiteDesignService::class);
    expect($design->draft()['header']['layout'])->toBe('split')
        ->and($design->published()['header']['layout'])->toBe('logo_left');

    Livewire::test(Design::class)->call('publish');

    expect($design->published()['header']['layout'])->toBe('split');
});

test('invalid values show on the field instead of saving', function () {
    Livewire::test(Design::class)
        ->set('data.theme.colors.light.primary', 'not-a-colour')
        ->call('saveDraft')
        ->assertHasErrors();

    expect(DesignVersion::query()->count())->toBe(0);
});

test('a conflicting edit from another tab is refused', function () {
    $page = Livewire::test(Design::class);

    Livewire::test(Design::class)->set('data.header.layout', 'centered')->call('saveDraft');

    expect(fn () => $page->set('data.header.layout', 'minimal')->call('saveDraft'))->toThrow(Halt::class);

    expect(app(SiteDesignService::class)->draft()['header']['layout'])->toBe('centered');
});

test('contrast warnings follow the colours being edited', function () {
    $page = Livewire::test(Design::class);
    expect($page->instance()->contrastWarnings())->toBe([]);

    $page->set('data.theme.colors.light.text', '#eeeeee');
    expect($page->instance()->contrastWarnings())->not->toBe([]);
});

test('restoring a version and discarding unpublished changes', function () {
    Livewire::test(Design::class)->set('data.header.layout', 'split')->call('saveDraft')->call('publish');
    $live = app(SiteDesignService::class)->state()->publishedVersion;

    Livewire::test(Design::class)->set('data.header.layout', 'centered')->call('saveDraft');

    Livewire::test(Design::class)->call('restoreVersion', $live->getKey())
        ->assertSet('data.header.layout', 'split');

    Livewire::test(Design::class)->set('data.header.layout', 'minimal')->call('saveDraft')
        ->call('discard')
        ->assertSet('data.header.layout', 'split');
});

test('creating and revoking a preview link from the page', function () {
    Livewire::test(Design::class)->call('createPreviewLink', 24);

    $link = DesignPreviewToken::query()->sole();
    expect($link->isActive())->toBeTrue();

    Livewire::test(Design::class)->call('revokePreviewLink', $link->getKey());

    expect($link->fresh()->isActive())->toBeFalse();
});

test('the Design page links to the theme presets, saving unsaved changes first', function () {
    Livewire::test(Design::class)
        ->set('data.theme.colors.light.primary', '#123456')
        ->callAction(TestAction::make('choosePreset')->schemaComponent('themePreset', 'form'))
        ->assertRedirect(ThemePresetsPage::getUrl());

    expect(app(SiteDesignService::class)->draft()['theme']['colors']['light']['primary'])->toBe('#123456');
});

test('the custom design permission is listed in the roles screen', function () {
    $role = Role::findByName('editor', 'web');

    $this->actingAs(cmsUser('admin'))
        ->get('/admin/users/roles/'.$role->getKey().'/edit')
        ->assertOk()
        ->assertSee('Manage the website design');
});

test('a design cached before an update still gets the options the update added', function () {
    $old = DesignDocument::defaults();
    unset($old['header']['show_search']);
    Cache::forever(SiteDesignService::CACHE_KEY, $old);

    expect(app(SiteDesignService::class)->published()['header']['show_search'])->toBeTrue();
});
