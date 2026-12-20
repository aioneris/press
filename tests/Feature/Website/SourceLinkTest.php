<?php

use App\Filament\Pages\Design;
use App\Filament\Pages\SiteSettings;
use App\Models\Setting;
use App\Models\User;
use App\Services\Design\DesignDocument;
use App\Services\Design\SiteDesignService;
use App\Services\Website\SiteInfo;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Inertia\Testing\AssertableInertia as Assert;
use Livewire\Livewire;

/*
 * The "Source code" link in the website footer, where visitors get the code
 * the website runs on.
 */

function footerSource(?string $url): void
{
    test()->get('/')->assertOk()->assertInertia(fn (Assert $page) => $page->where('design.footer.source_url', $url));
}

beforeEach(fn () => Filament::setCurrentPanel('admin'));

test('the footer links to the official code until the site names its own', function () {
    footerSource('https://github.com/aioneris/press');

    setSetting(SiteInfo::SOURCE_URL, 'https://git.example.com/our/press');
    footerSource('https://git.example.com/our/press');

    setSetting(SiteInfo::SOURCE_URL, '');
    footerSource('https://github.com/aioneris/press');
});

test('an unsafe address is never linked', function (string $address) {
    setSetting(SiteInfo::SOURCE_URL, $address);

    footerSource('https://github.com/aioneris/press');
})->with(['javascript:alert(1)', '//evil.example', '/relative']);

test('designs saved before the link existed show it', function () {
    $saved = DesignDocument::defaults();
    unset($saved['footer']['show_source_link']);

    expect(DesignDocument::hydrate($saved)['footer']['show_source_link'])->toBeTrue();
});

test('the link can be switched off on the design page', function () {
    $this->actingAs(cmsUser('administrator'));

    Livewire::test(Design::class)->set('data.footer.show_source_link', false)->call('saveDraft')->assertHasNoErrors();
    expect(app(SiteDesignService::class)->draft()['footer']['show_source_link'])->toBeFalse();
    footerSource('https://github.com/aioneris/press');

    Livewire::test(Design::class)->call('publish');
    footerSource(null);
});

test('the address is set in site settings', function () {
    $this->actingAs(cmsUser(User::superAdminRoleName()));
    foreach (['site.name' => 'Acme', 'site.url' => 'acme.test', 'site.description' => 'Plants', 'site.timezone' => 'UTC', 'site.language' => 'en'] as $key => $value) {
        setSetting($key, $value);
    }
    $save = TestAction::make('save')->schemaComponent();

    $page = Livewire::test(SiteSettings::class)
        ->set('data.site.source_url', 'javascript:alert(1)')->callAction($save)->assertHasErrors('data.site.source_url');
    expect(Setting::getValue(SiteInfo::SOURCE_URL))->toBeNull();

    $page->set('data.site.source_url', 'https://git.example.com/our/press')->callAction($save)->assertHasNoErrors();
    footerSource('https://git.example.com/our/press');

    $page->set('data.site.source_url', '')->callAction($save)->assertHasNoErrors();
    footerSource('https://github.com/aioneris/press');
});
