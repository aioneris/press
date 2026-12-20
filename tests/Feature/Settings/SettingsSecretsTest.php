<?php

use App\Filament\Pages\SiteSettings;
use App\Models\AuditEvent;
use App\Models\Setting;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/*
 * Saved credentials never reach the browser, and only super admins set them.
 */

function storeSecret(string $key, string $value): void
{
    Setting::updateOrCreate(['key' => $key], ['value' => $value, 'type' => 'string', 'group' => str($key)->before('.')->value()]);
}

function settingsEditor(): User
{
    $staff = User::factory()->create();
    $staff->givePermissionTo(Permission::findOrCreate('modify_settings_role', 'web'));

    return $staff->fresh();
}

beforeEach(function () {
    $this->seed(DatabaseSeeder::class);
    storeSecret('updates.token', 'github-secret-token');
    storeSecret('payments.stripe.secret_key', 'sk_live_saved_secret');
    storeSecret('email.resend.api_key', 're_saved_secret');
    storeSecret('captcha.turnstile.secret_key', 'turnstile-saved-secret');
});

test('no saved secret is sent to the browser, even to a super admin', function () {
    $this->actingAs(cmsUser('admin'));

    $page = Livewire::test(SiteSettings::class)->assertSee('Saved. Type to replace.');
    $sent = json_encode($page->get('data')).$page->html();

    expect($sent)->not->toContain('github-secret-token')
        ->not->toContain('sk_live_saved_secret')
        ->not->toContain('re_saved_secret')
        ->not->toContain('turnstile-saved-secret');
});

test('saving without typing a secret keeps it, and typing one replaces it', function () {
    $this->actingAs(cmsUser('admin'));

    Livewire::test(SiteSettings::class)
        ->set('data.site.description', 'A new description')
        ->set('data.email.resend.api_key', 're_replaced')
        ->call('submit')
        ->assertHasNoErrors()
        ->assertSet('data.email.resend.api_key', '');

    expect(Setting::getValue('payments.stripe.secret_key'))->toBe('sk_live_saved_secret')
        ->and(Setting::getValue('email.resend.api_key'))->toBe('re_replaced')
        ->and(Setting::getValue('updates.token'))->toBe('github-secret-token');

    $event = AuditEvent::query()->where('action', 'settings.updated')->sole();
    expect($event->properties['changed'])->toContain('site.description', 'email.resend.api_key')
        ->not->toContain('payments.stripe.secret_key')
        ->and(json_encode($event->properties))->not->toContain('re_replaced');
});

test('staff who may change settings do not see or change credentials', function () {
    $this->actingAs(settingsEditor());
    $mailer = Setting::getValue('email.client_name');
    $sending = Setting::getBooleanValue('features.email_sending', false);

    $page = Livewire::test(SiteSettings::class)
        ->assertOk()
        ->assertDontSee(__('message.resend_api_key'))
        ->assertDontSee(__('message.email_sending'))
        ->assertDontSee(__('message.enable_social_login'))
        ->assertSee('Let people create accounts')
        ->assertDontSee(__('message.stripe_secret_key'))
        ->set('data.site.description', 'Changed by staff')
        ->set('data.email.client_name', 'log')
        ->set('data.features.email_sending', ! $sending)
        ->set('data.features.enable_email_verification', true)
        ->set('data.email.resend.api_key', 're_attacker')
        ->set('data.social.google.client_id', 'attacker')
        ->set('data.storage.bucket', 'attacker')
        ->set('data.payments.stripe.secret_key', 'sk_attacker')
        ->set('data.logging.zinalog.url', 'https://attacker.example')
        ->call('submit')
        ->assertHasNoErrors();

    expect(Setting::getValue('site.description'))->toBe('Changed by staff')
        ->and(Setting::getValue('email.client_name'))->toBe($mailer)
        ->and(Setting::getBooleanValue('features.email_sending', false))->toBe($sending)
        ->and(Setting::getBooleanValue('features.enable_email_verification', false))->toBeFalse()
        ->and(Setting::getValue('email.resend.api_key'))->toBe('re_saved_secret')
        ->and(Setting::getValue('payments.stripe.secret_key'))->toBe('sk_live_saved_secret')
        ->and(Setting::getValue('social.google.client_id'))->not->toBe('attacker')
        ->and(Setting::getValue('storage.bucket'))->not->toBe('attacker')
        ->and(Setting::getValue('logging.zinalog.url'))->not->toBe('https://attacker.example');

    $page->call('sendTestEmail')->assertForbidden();
});

test('testing Zinalog never sends the saved key to another server', function () {
    Http::fake();
    storeSecret('logging.zinalog.url', 'https://logs.example');
    storeSecret('logging.zinalog.api_key', 'saved-key');
    $this->actingAs(cmsUser('admin'));

    Livewire::test(SiteSettings::class)->set('data.logging.zinalog.url', 'https://other.example')->call('testZinalog');
    Http::assertNothingSent();

    Livewire::test(SiteSettings::class)->call('testZinalog');
    Http::assertSent(fn ($request) => str_starts_with($request->url(), 'https://logs.example'));
});
