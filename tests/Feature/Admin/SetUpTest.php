<?php

use App\Filament\Pages\SetUp;
use App\Models\Page;
use App\Models\Setting;
use App\Models\User;
use App\Services\Design\SiteDesignService;
use App\Services\Design\ThemePresets;
use App\Services\Website\Homepage;
use App\Support\StarterAccounts;
use App\Templates\StarterTemplates;
use App\Templates\TemplateInstaller;
use Database\Seeders\DatabaseSeeder;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Storage::fake('public');
    Storage::fake('local');
});

function freshInstall(): void
{
    Setting::query()->updateOrCreate(['key' => SetUp::SETTING], ['value' => 'false', 'type' => 'boolean', 'group' => 'siteSettings']);
}

function setupData(array $overrides = []): array
{
    return [
        'site_name' => 'Brightline',
        'description' => 'Advice for growing companies.',
        'language' => 'en',
        'timezone' => 'Europe/London',
        'name' => 'Ruth Owner',
        'email' => 'ruth@brightline.test',
        'email_confirmation' => 'ruth@brightline.test',
        'password' => 'A-much-better-pass-42',
        'password_confirmation' => 'A-much-better-pass-42',
        'template' => 'corporate',
        'preset' => 'clean',
        'homepage' => 'template',
        ...$overrides,
    ];
}

test('a fresh install sends the super admin to setup, and only them', function () {
    freshInstall();

    $this->actingAs(cmsUser('admin'))->get('/admin')->assertRedirect(SetUp::getUrl());
    $this->get(SetUp::getUrl())->assertOk()->assertSee('Set up your website');
});

test('other staff are never sent to setup', function () {
    freshInstall();

    $this->actingAs(cmsUser('administrator'))->get('/admin')->assertOk();
    $this->get(SetUp::getUrl())->assertForbidden();
});

test('installs upgraded from earlier versions never see setup', function () {
    $this->actingAs(cmsUser('admin'))->get('/admin')->assertOk();
    $this->get(SetUp::getUrl())->assertForbidden();
});

test('setup names the site, replaces the starter account and installs the chosen template', function () {
    freshInstall();
    $admin = cmsUser('admin');
    $admin->forceFill(['email' => 'demo@pressbyc.com', 'password' => 'password', 'must_change_password' => true])->save();
    $this->actingAs($admin);

    Livewire::test(SetUp::class)
        ->assertSet('data.email', '')
        ->fillForm(setupData())
        ->call('finish')
        ->assertHasNoFormErrors()
        ->assertRedirect('/admin');

    $admin->refresh();
    expect(Setting::getValue('site.name'))->toBe('Brightline')
        ->and(Setting::getValue('site.timezone'))->toBe('Europe/London')
        ->and($admin->email)->toBe('ruth@brightline.test')
        ->and($admin->name)->toBe('Ruth Owner')
        ->and(Hash::check('A-much-better-pass-42', $admin->password))->toBeTrue()
        ->and($admin->must_change_password)->toBeFalse()
        ->and(SetUp::pending())->toBeFalse()
        ->and(app(Homepage::class)->configuredId())->toBe(Page::query()->where('published_slug', 'home')->sole()->id);

    $this->get('/')->assertOk()->assertSee('Clear advice for growing companies');

    // Setup closes for good.
    $this->get(SetUp::getUrl())->assertForbidden();
    $this->get('/admin')->assertOk();
});

test('the starter password cannot be kept', function () {
    freshInstall();
    $admin = cmsUser('admin');
    $admin->forceFill(['password' => 'password'])->save();
    $admin->forceFill(['must_change_password' => true])->save();
    $this->actingAs($admin);

    Livewire::test(SetUp::class)
        ->fillForm(setupData(['password' => null, 'password_confirmation' => null]))
        ->call('finish')
        ->assertHasFormErrors(['password' => 'required']);

    Livewire::test(SetUp::class)
        ->fillForm(setupData(['password' => 'password', 'password_confirmation' => 'password']))
        ->call('finish')
        ->assertHasFormErrors(['password']);

    expect(SetUp::pending())->toBeTrue();
});

test('a mistyped email is caught before it replaces the sign-in', function () {
    freshInstall();
    $admin = cmsUser('admin');
    $this->actingAs($admin);

    Livewire::test(SetUp::class)
        ->fillForm(setupData(['email_confirmation' => 'ruth@brightlnie.test']))
        ->call('finish')
        ->assertHasFormErrors(['email_confirmation']);

    expect($admin->fresh()->email)->not->toBe('ruth@brightline.test')
        ->and(SetUp::pending())->toBeTrue();
});

test('choosing no template keeps the starter homepage and applies the chosen theme', function () {
    freshInstall();
    $this->actingAs(cmsUser('admin'));

    Livewire::test(SetUp::class)
        ->fillForm(setupData(['template' => 'blank', 'preset' => 'bold']))
        ->call('finish')
        ->assertHasNoFormErrors();

    $home = Page::query()->sole();

    expect($home->published_slug)->toBe('home')
        ->and(app(Homepage::class)->configuredId())->toBe($home->id)
        ->and(app(SiteDesignService::class)->published()['theme']['preset'])->toBe('bold');
});

test('a different theme than the template\'s own is respected', function () {
    freshInstall();
    $this->actingAs(cmsUser('admin'));

    Livewire::test(SetUp::class)
        ->fillForm(setupData(['template' => 'portfolio', 'preset' => 'editorial', 'homepage' => 'starter']))
        ->call('finish')
        ->assertHasNoFormErrors();

    // The starter homepage stays at /home; the template's own home page moves aside.
    expect(app(SiteDesignService::class)->published()['theme']['preset'])->toBe('editorial')
        ->and(app(Homepage::class)->configuredId())->toBe(Page::query()->where('published_slug', 'home')->value('id'))
        ->and(Page::query()->where('published_slug', 'home-2')->exists())->toBeTrue()
        ->and(Page::query()->where('published_slug', 'about')->exists())->toBeTrue();
});

test('setup can be skipped once and does not come back', function () {
    freshInstall();
    $this->actingAs(cmsUser('admin'));

    Livewire::test(SetUp::class)->callAction('skip')->assertRedirect('/admin');

    expect(SetUp::pending())->toBeFalse();
    $this->get('/admin')->assertOk();
});

test('seeding a fresh database turns setup on, but not for a site that has content', function () {
    $this->seed(DatabaseSeeder::class);
    expect(SetUp::pending())->toBeTrue();

    // The starter homepage every new site gets is not "content" for this purpose.
    $this->seed(DatabaseSeeder::class);
    expect(SetUp::pending())->toBeTrue();

    Setting::query()->where('key', SetUp::SETTING)->delete();
    app(TemplateInstaller::class)->install(cmsUser('admin'), app(StarterTemplates::class)->get('blog'));
    $this->seed(DatabaseSeeder::class);

    expect(SetUp::pending())->toBeFalse();
});

test('seeding a site in use never brings back the accounts with the public password', function () {
    freshInstall();
    $owner = User::where('email', StarterAccounts::ADMIN)->firstOrFail();
    $owner->forceFill(['email' => 'owner@example.com', 'password' => 'A-real-secret-99', 'must_change_password' => false])->save();
    StarterAccounts::removeUnusedMembers($owner);

    $this->seed(DatabaseSeeder::class);
    expect(User::withTrashed()->whereIn('email', [StarterAccounts::ADMIN, ...StarterAccounts::MEMBERS])->exists())->toBeFalse();

    // Nor when the site has been set up and its last super admin is gone.
    Setting::query()->updateOrCreate(['key' => SetUp::SETTING], ['value' => 'true', 'type' => 'boolean', 'group' => 'siteSettings']);
    $owner->syncRoles([]);
    $this->seed(DatabaseSeeder::class);
    expect(User::withTrashed()->where('email', StarterAccounts::ADMIN)->exists())->toBeFalse();
});

test('setup removes the demo members, whose password is public, unless someone took one over', function () {
    freshInstall();
    expect(User::query()->whereIn('email', StarterAccounts::MEMBERS)->count())->toBe(2);

    // user2 chose a real password, so it is someone's account now.
    User::where('email', 'user2@pressbyc.com')->firstOrFail()->forceFill(['password' => 'A-real-secret-99', 'must_change_password' => false])->save();

    $this->actingAs(cmsUser('admin'));

    Livewire::test(SetUp::class)
        ->assertSee('The demo member sign-ins')
        ->fillForm(setupData())
        ->call('finish')
        ->assertHasNoFormErrors();

    expect(User::withTrashed()->where('email', 'user1@pressbyc.com')->exists())->toBeFalse()
        ->and(User::where('email', 'user2@pressbyc.com')->exists())->toBeTrue();
});

test('skipping setup removes the demo members too', function () {
    freshInstall();
    $this->actingAs(cmsUser('admin'));

    Livewire::test(SetUp::class)->callAction('skip');

    expect(User::withTrashed()->whereIn('email', StarterAccounts::MEMBERS)->exists())->toBeFalse();
});

test('a theme chosen before setup stays, with the changes made to it', function () {
    freshInstall();
    $admin = cmsUser('admin');
    $design = app(SiteDesignService::class);
    $theme = ['preset' => 'editorial', ...ThemePresets::get('editorial')];
    $theme['layout']['button'] = 'pill';
    $design->saveDraft($admin, [...$design->draft(), 'theme' => $theme], $design->state()->lock_version);
    $this->actingAs($admin);

    Livewire::test(SetUp::class)
        ->assertFormSet(['preset' => 'editorial'])
        ->set('data.template', 'portfolio')
        ->assertFormSet(['preset' => 'editorial'])
        ->fillForm(setupData(['template' => 'portfolio', 'preset' => 'editorial']))
        ->call('finish')
        ->assertHasNoFormErrors();

    expect($design->published()['theme'])->toEqual($theme);
});
