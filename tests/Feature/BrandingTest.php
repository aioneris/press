<?php

use App\Models\Setting;
use Inertia\Testing\AssertableInertia as Assert;

function brandingMigration(string $file): object
{
    return require database_path("migrations/{$file}.php");
}

function storeSiteSetting(string $key, string $value): void
{
    Setting::updateOrCreate(['key' => $key], ['value' => $value, 'type' => 'string', 'group' => 'siteSettings']);
}

test('the landing page renders with the Press by C branding', function () {
    $this->withoutVite();

    $this->get('/')
        ->assertOk()
        ->assertSee('/favicon.svg', false)
        ->assertDontSee('fonts.bunny.net', false)
        ->assertSee('Press by C')
        ->assertInertia(fn (Assert $page) => $page
            ->component('website/no-homepage')
            ->has('features.registration'));
});

test('a site still on the Press by C defaults ends up as Press by C', function () {
    storeSiteSetting('site.name', 'Press by C');
    storeSiteSetting('site.url', 'saasphp.com');
    storeSiteSetting('site.description', 'Press by C is a powerful SaaS application framework.');

    brandingMigration('2026_12_09_200001_rebrand_default_site_settings')->up();

    expect(Setting::getValue('site.name'))->toBe('Press by C')
        ->and(Setting::getValue('site.url'))->toBe('pressbyc.com');

    brandingMigration('2026_12_14_000001_move_defaults_to_pressbyc_domain')->up();

    expect(Setting::getValue('site.url'))->toBe('pressbyc.com');

    brandingMigration('2026_12_10_000003_rename_product_to_press_by_c')->up();

    expect(Setting::getValue('site.name'))->toBe('Press by C')
        ->and(Setting::getValue('site.description'))->toBe('Press by C is a flexible website platform for businesses, portfolios, products and personal sites.');
});

test('the pressbyc.com move can be rolled back and keeps a changed site address', function () {
    $migration = brandingMigration('2026_12_14_000001_move_defaults_to_pressbyc_domain');

    storeSiteSetting('site.url', 'pressbyc.com');
    $migration->down();
    expect(Setting::getValue('site.url'))->toBe('pressbyc.com');

    storeSiteSetting('site.url', 'studio.example.com');
    $migration->up();
    expect(Setting::getValue('site.url'))->toBe('studio.example.com');
});

test('the Press by C rename can be rolled back', function () {
    storeSiteSetting('site.name', 'Press by C');

    $migration = brandingMigration('2026_12_10_000003_rename_product_to_press_by_c');
    $migration->up();
    expect(Setting::getValue('site.name'))->toBe('Press by C');

    $migration->down();
    expect(Setting::getValue('site.name'))->toBe('Press by C');
});

test('the rebrand migrations keep values an administrator has changed', function () {
    storeSiteSetting('site.name', 'My Studio');
    storeSiteSetting('site.url', 'studio.example.com');
    storeSiteSetting('site.description', 'We make furniture.');

    brandingMigration('2026_12_09_200001_rebrand_default_site_settings')->up();
    brandingMigration('2026_12_10_000003_rename_product_to_press_by_c')->up();

    expect(Setting::getValue('site.name'))->toBe('My Studio')
        ->and(Setting::getValue('site.url'))->toBe('studio.example.com')
        ->and(Setting::getValue('site.description'))->toBe('We make furniture.');
});
