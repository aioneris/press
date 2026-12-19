<?php

use App\Filament\Pages\Auth\Login;
use App\Models\MagicLink;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\SignInCode;
use App\Services\Auth\EmailSignIn;
use App\Support\Features;
use Filament\Facades\Filament;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;

/*
 * Ways around the sign-in checks that must stay closed.
 */

function withTwoFactor(User $user): User
{
    $user->forceFill(['two_factor_secret' => encrypt('ABCDEFGHIJKLMNOP'), 'two_factor_recovery_codes' => [], 'two_factor_confirmed_at' => now()])->save();

    return $user->fresh();
}

function signInSetting(string $key, string $value, string $type = 'string'): void
{
    Setting::updateOrCreate(['key' => $key], ['value' => $value, 'type' => $type, 'group' => str($key)->before('.')->value()]);
}

/** The code and link last emailed to an address. */
function lastSignInEmail(): SignInCode
{
    $last = null;
    Notification::assertSentOnDemand(SignInCode::class, function (SignInCode $mail) use (&$last): bool {
        $last = $mail;

        return true;
    });

    return $last;
}

beforeEach(function () {
    Notification::fake();
    Filament::setCurrentPanel('admin');
});

test('the admin sign-in asks for the two-factor code', function () {
    $admin = withTwoFactor(cmsUser('admin'));

    Livewire::test(Login::class)
        ->fillForm(['email' => $admin->email, 'password' => 'password'])
        ->call('authenticate')
        ->assertRedirect(route('two-factor.login'));

    $this->assertGuest();
    expect(session('login.id'))->toBe($admin->getKey())
        ->and(session('url.intended'))->toBe(Filament::getUrl());
});

test('the admin sign-in does not say a password is right to accounts that may not use it', function () {
    $member = withTwoFactor(User::factory()->create(['password' => Hash::make('password')]));

    Livewire::test(Login::class)
        ->fillForm(['email' => $member->email, 'password' => 'password'])
        ->call('authenticate')
        ->assertHasFormErrors(['email'])
        ->assertNoRedirect();
});

test('the admin sign-in still works without two-factor', function () {
    $admin = cmsUser('admin');

    Livewire::test(Login::class)->fillForm(['email' => $admin->email, 'password' => 'password'])->call('authenticate');

    $this->assertAuthenticatedAs($admin);
});

test('social sign-in asks for the two-factor code', function () {
    signInSetting(Features::SOCIAL_LOGIN, 'true', 'boolean');
    signInSetting('social.google.client_id', 'id');
    signInSetting('social.google.client_secret', 'secret');
    $user = withTwoFactor(User::factory()->create());
    $user->forceFill(['oauth_provider' => 'google', 'oauth_provider_id' => '99'])->save();
    $google = (new SocialiteUser)->setRaw(['email_verified' => true])->map(['id' => '99', 'email' => $user->email, 'name' => 'A']);
    Socialite::shouldReceive('driver->user')->andReturn($google);

    $this->get('/auth/google/callback')->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
});

test('emailed links and the sitemap never use a host the visitor made up', function () {
    config(['app.url' => 'https://site.example', 'app.hosts' => ['www.site.example']]);
    $user = User::factory()->create();

    $this->post('http://evil.example/forgot-password', ['login' => $user->email]);
    $this->post('http://evil.example/magic/send', ['email' => $user->email]);

    Notification::assertSentTo($user, ResetPassword::class, fn (ResetPassword $mail) => str_starts_with($mail->toMail($user)->actionUrl, 'https://site.example/'));
    expect(lastSignInEmail()->url)->toStartWith('https://site.example/')
        ->and($this->get('http://evil.example/sitemap.xml')->assertOk()->getContent())->not->toContain('evil.example');

    // Its own other hosts keep their links.
    $this->get('http://www.site.example/register')->assertRedirect('http://www.site.example/login?mode=register');
});

test('codes cannot be guessed from many addresses, and the link keeps working', function () {
    $user = User::factory()->create(['email' => 'owner@example.com']);

    foreach (range(1, 6) as $i) {
        $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])->post(route('magic.send'), ['email' => $user->email]);
        $wrong = lastSignInEmail()->code === '000000' ? '000001' : '000000';

        foreach (range(1, 5) as $guess) {
            $this->withServerVariables(['REMOTE_ADDR' => "10.0.0.{$i}"])->post(route('magic.confirm'), ['email' => $user->email, 'code' => $wrong]);
        }
    }

    $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.9'])->post(route('magic.send'), ['email' => $user->email]);
    $email = lastSignInEmail();
    expect(app(EmailSignIn::class)->verify($user->email, $email->code))->toBeNull();

    parse_str((string) parse_url($email->url, PHP_URL_QUERY), $query);
    expect(app(EmailSignIn::class)->verify($user->email, $query['code'])?->is($user))->toBeTrue();
});

test('a code stops working after five wrong tries', function () {
    $user = User::factory()->create();
    $signIn = app(EmailSignIn::class);
    $signIn->send($user->email);
    $code = lastSignInEmail()->code;

    foreach (range(1, 5) as $i) {
        $signIn->verify($user->email, $code === '000000' ? '000001' : '000000');
    }

    expect($signIn->verify($user->email, $code))->toBeNull()
        ->and(MagicLink::query()->latest('id')->first()->attempts)->toBe(5);
});

test('the password of an account made by someone else stops working once the owner signs in', function () {
    $account = User::factory()->unverified()->create(['password' => Hash::make('attacker-password')]);
    $signIn = app(EmailSignIn::class);

    $signIn->send($account->email);
    $signIn->verify($account->email, lastSignInEmail()->code);

    expect($account->fresh()->email_verified_at)->not->toBeNull()
        ->and(Hash::check('attacker-password', $account->fresh()->password))->toBeFalse();
});

test('signing in by code keeps the password of an address already confirmed', function () {
    $user = User::factory()->create(['password' => Hash::make('password')]);
    $signIn = app(EmailSignIn::class);

    $signIn->send($user->email);
    $signIn->verify($user->email, lastSignInEmail()->code);

    expect(Hash::check('password', $user->fresh()->password))->toBeTrue();
});

test('staff signed in as a member cannot touch how the member signs in', function () {
    $member = withTwoFactor(User::factory()->create(['email' => 'member@example.com']));
    $this->actingAs($member)->withSession(['impersonator_id' => cmsUser('admin')->getKey()]);

    $this->getJson('/user/two-factor-secret-key')->assertForbidden();
    $this->getJson('/user/two-factor-recovery-codes')->assertForbidden();
    $this->put('/user/profile-information', ['name' => 'x', 'email' => 'taken@example.com'])->assertForbidden();
    $this->delete('/user/two-factor-authentication')->assertForbidden();

    expect($member->fresh()->email)->toBe('member@example.com')
        ->and($member->fresh()->two_factor_secret)->not->toBeNull();
});

test('resetting the password signs out sessions opened before it', function () {
    $user = User::factory()->create(['password' => Hash::make('password')]);
    $this->post('/login', ['login' => $user->email, 'password' => 'password']);
    $old = session()->all();

    $token = 'token';
    DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => Hash::make($token), 'created_at' => now()]);
    Auth::forgetGuards();
    $this->flushSession();
    $this->post('/reset-password', ['token' => $token, 'email' => $user->email, 'password' => 'brand-new-1', 'password_confirmation' => 'brand-new-1']);

    Auth::forgetGuards();
    $this->flushSession();
    $this->withSession($old)->put('/user/profile-information', ['name' => 'Still here', 'email' => $user->email]);

    expect($user->fresh()->name)->not->toBe('Still here');
});
