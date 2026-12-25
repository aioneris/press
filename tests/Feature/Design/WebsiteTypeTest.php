<?php

use App\Filament\Pages\Design;
use App\Filament\Pages\WebsiteType;
use App\Models\Page;
use App\Models\Setting;
use App\Services\Design\SiteDesignService;
use App\Services\Website\Homepage;
use App\Templates\TemplateInstaller;
use Database\Seeders\DatabaseSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Storage::fake('public');
    Storage::fake('local');
    $this->seed(DatabaseSeeder::class);
    $this->actingAs(cmsUser('admin'));
});

test('a new site is the Starter type, shown as the current one', function () {
    expect(Setting::getValue(TemplateInstaller::SITE_TYPE))->toBe('starter');

    $types = collect(Livewire::test(WebsiteType::class)->instance()->siteTypeCards())->keyBy('key');

    expect($types->keys()->first())->toBe('starter')
        ->and($types['starter']['current'])->toBeTrue()
        ->and($types['portfolio']['current'])->toBeFalse();
});

test('switching type warns what changes and needs a tick to confirm', function () {
    Livewire::test(WebsiteType::class)
        ->mountAction(TestAction::make('changeSiteType')->arguments(['template' => 'portfolio']))
        ->assertMountedActionModalSee(['Switch to Portfolio website?', 'Replaces the header, footer, menus and theme', 'Removes the starter homepage', 'your existing pages, posts and uploads are not deleted'])
        // The starter homepage is removed first, so no page has to move to a new address.
        ->assertMountedActionModalDontSee('home-2')
        ->callMountedAction()
        ->assertHasActionErrors(['understood' => 'accepted']);

    expect(Setting::getValue(TemplateInstaller::SITE_TYPE))->toBe('starter');
});

test('switching type installs the new website and makes its home page the homepage', function () {
    Livewire::test(WebsiteType::class)
        ->callAction(TestAction::make('changeSiteType')->arguments(['template' => 'portfolio']), ['understood' => true])
        ->assertHasNoActionErrors()
        ->assertNotified('The website is now a Portfolio website')
        ->assertSee('Portfolio website');

    $home = Page::query()->where('published_slug', 'home')->sole();

    expect(Setting::getValue(TemplateInstaller::SITE_TYPE))->toBe('portfolio')
        ->and(app(Homepage::class)->configuredId())->toBe($home->id)
        // The untouched starter homepage made way, so nothing moved to /home-2.
        ->and(Page::query()->withTrashed()->where('published_slug', 'home-2')->exists())->toBeFalse()
        ->and(app(SiteDesignService::class)->published()['theme']['preset'])->toBe('minimal');
});

test('the page sits under Design, says pages are kept and shows each type as a card', function () {
    Livewire::test(WebsiteType::class)
        ->assertOk()
        ->assertSee(['Website type', 'Your pages and posts are kept', 'never deletes', 'Starter homepage', 'Portfolio website', 'Current']);

    expect(WebsiteType::getNavigationGroup())->toBe('Publish')
        ->and(WebsiteType::getNavigationParentItem())->toBe(Design::getNavigationLabel());
});

test('only people who manage settings can switch type', function () {
    // Administrators edit the design, but site settings are the super admin's.
    $this->actingAs(cmsUser('administrator'));

    Livewire::test(WebsiteType::class)->assertForbidden();
    expect(WebsiteType::canAccess())->toBeFalse()
        ->and(Setting::getValue(TemplateInstaller::SITE_TYPE))->toBe('starter');
});
