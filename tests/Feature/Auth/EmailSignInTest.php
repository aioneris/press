<?php

use App\Models\MagicLink;
use App\Models\Setting;
use App\Models\User;
use App\Notifications\AccountApproved;
use App\Notifications\SignInCode;
use App\Services\Auth\EmailSignIn;
use App\Support\Features;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Inertia\Testing\AssertableInertia as Assert;
use Symfony\Component\Mailer\Exception\TransportException;

/**
 * Sign-in and sign-up on one page: passwords, codes sent by email, the
 * waiting list, maintenance mode and Cloudflare email sending.
 */
function authSetting(string $key, mixed $value): void
{
    Setting::updateOrCreate(['key' => $key], [
        'value' => is_bool($value) ? ($value ? 'true' : 'false') : (string) $value,
        'type' => is_bool($value) ? 'boolean' : 'string',
        'group' => str($key)->before('.')->value(),
    ]);
}

/** Ask for a code and return the code that was emailed. */
function emailedCode(string $email, ?string $name = null): string
{
    $code = null;

    test()->post(route('magic.send'), array_filter(['email' => $email, 'name' => $name]));

    Notification::assertSentOnDemand(SignInCode::class, function (SignInCode $notification, array $channels, AnonymousNotifiable $notifiable) use ($email, &$code) {
        $code = $notification->code;

        return $notifiable->routes['mail'] === $email;
    });

    return (string) $code;
}

beforeEach(function () {
    Notification::fake();
});

test('one page signs in and signs up; the old pages lead to it', function () {
    $this->get(route('magic.login'))->assertRedirect(route('login', ['mode' => 'email']));

    $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('auth/login')
        ->where('features.password_login', true)
        ->where('features.magic_link', true));
});

test('a code keeps people signed in only when they ask for it', function (array $asked, bool $kept) {
    User::factory()->create(['email' => 'ada@example.com']);

    $response = $this->post(route('magic.confirm'), ['email' => 'ada@example.com', 'code' => emailedCode('ada@example.com')] + $asked);

    $this->assertAuthenticated();
    $cookie = auth()->guard()->getRecallerName();
    $kept ? $response->assertCookie($cookie) : $response->assertCookieMissing($cookie);
})->with([
    'not asked' => [[], false],
    'asked' => [['remember' => true], true],
]);

test('an emailed code signs an existing account in once', function () {
    $user = User::factory()->create(['email' => 'ada@example.com']);

    $code = emailedCode('ada@example.com');

    expect($code)->toMatch('/^\d{6}$/');
    $this->assertDatabaseHas('magic_links', ['user_id' => $user->id, 'email' => 'ada@example.com', 'used_at' => null]);

    $this->get(route('login', ['mode' => 'code']))->assertInertia(fn (Assert $page) => $page->where('codeSentTo', 'ada@example.com'));

    $this->post(route('magic.confirm'), ['email' => 'ada@example.com', 'code' => $code])->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($user);

    auth()->logout();

    $this->post(route('magic.confirm'), ['email' => 'ada@example.com', 'code' => $code])->assertSessionHasErrors('code');
    $this->assertGuest();
});

test('the same answer is given whether or not an account exists', function () {
    authSetting(Features::REGISTRATION, false);

    $this->post(route('magic.send'), ['email' => 'nobody@example.com'])
        ->assertRedirect(route('login', ['mode' => 'code']))
        ->assertSessionHas('status');

    Notification::assertNothingSent();
});

test('the link in the email shows a confirmation page before signing in', function () {
    $user = User::factory()->create();
    $token = 'link-token-that-is-forty-characters-long';

    MagicLink::create([
        'user_id' => $user->id,
        'email' => $user->email,
        'code' => Hash::make($token),
        'otp' => Hash::make('123456'),
        'expires_at' => now()->addMinutes(5),
    ]);

    $this->get(route('magic.verify', ['email' => $user->email, 'code' => $token]))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('auth/magic-confirm'));
    $this->assertGuest();

    $this->post(route('magic.confirm'), ['email' => $user->email, 'code' => $token])->assertRedirect(route('dashboard'));
    $this->assertAuthenticatedAs($user);
});

test('expired codes and too many wrong guesses stop working', function () {
    $user = User::factory()->create(['email' => 'grace@example.com']);
    $code = emailedCode('grace@example.com');

    foreach (range(1, EmailSignIn::MAX_ATTEMPTS) as $ignored) {
        $this->post(route('magic.confirm'), ['email' => 'grace@example.com', 'code' => $code === '000000' ? '111111' : '000000']);
    }

    $this->post(route('magic.confirm'), ['email' => 'grace@example.com', 'code' => $code])->assertSessionHasErrors('code');
    $this->assertGuest();

    $fresh = emailedCode('grace@example.com');
    $this->travel(EmailSignIn::MINUTES + 1)->minutes();

    $this->post(route('magic.confirm'), ['email' => 'grace@example.com', 'code' => $fresh])->assertSessionHasErrors('code');
    $this->assertGuest();
    expect($user->fresh())->not->toBeNull();
});

test('a new code replaces the previous one', function () {
    User::factory()->create(['email' => 'linus@example.com']);
    $first = emailedCode('linus@example.com');
    Notification::fake();
    $second = emailedCode('linus@example.com');

    if ($first !== $second) {
        $this->post(route('magic.confirm'), ['email' => 'linus@example.com', 'code' => $first])->assertSessionHasErrors('code');
    }

    $this->post(route('magic.confirm'), ['email' => 'linus@example.com', 'code' => $second])->assertRedirect(route('dashboard'));
});

test('signing up by email creates a verified account once the code is used', function () {
    authSetting(Features::REGISTRATION, true);

    $code = emailedCode('new@example.com', 'New Person');
    $this->assertDatabaseMissing('users', ['email' => 'new@example.com']);

    $this->post(route('magic.confirm'), ['email' => 'new@example.com', 'code' => $code])->assertRedirect(route('dashboard'));

    $user = User::query()->where('email', 'new@example.com')->firstOrFail();
    expect($user->name)->toBe('New Person')
        ->and($user->hasVerifiedEmail())->toBeTrue()
        ->and($user->isWaitlisted())->toBeFalse();
    $this->assertAuthenticatedAs($user);
});

test('the sign-in form alone creates an account for a new address', function () {
    authSetting(Features::REGISTRATION, true);

    $code = emailedCode('fresh.person@example.com');
    $this->assertDatabaseMissing('users', ['email' => 'fresh.person@example.com']);

    $this->post(route('magic.confirm'), ['email' => 'fresh.person@example.com', 'code' => $code])->assertRedirect(route('dashboard'));

    $user = User::query()->where('email', 'fresh.person@example.com')->firstOrFail();
    expect($user->name)->toBe('fresh.person')
        ->and($user->hasVerifiedEmail())->toBeTrue();
    $this->assertAuthenticatedAs($user);
});

test('no sign-up code is sent while registration is closed', function () {
    authSetting(Features::REGISTRATION, false);

    $this->post(route('magic.send'), ['email' => 'new@example.com', 'name' => 'New'])->assertSessionHas('status');

    Notification::assertNothingSent();
});

test('accounts with two-factor authentication still answer the challenge', function () {
    $user = User::factory()->create(['email' => 'tfa@example.com']);
    $user->forceFill(['two_factor_secret' => 'secret', 'two_factor_confirmed_at' => now()])->save();

    $code = emailedCode('tfa@example.com');

    $this->post(route('magic.confirm'), ['email' => 'tfa@example.com', 'code' => $code])->assertRedirect(route('two-factor.login'));
    $this->assertGuest();
});

test('with approval on, new accounts wait on the list until approved', function () {
    authSetting(Features::REGISTRATION, true);
    authSetting(Features::REGISTRATION_APPROVAL, true);

    $this->post('/register', [
        'name' => 'Waiting', 'email' => 'wait@example.com', 'password' => 'password', 'password_confirmation' => 'password',
    ])->assertRedirect(route('login'))->assertSessionHas('status');
    $this->assertGuest();

    $user = User::query()->where('email', 'wait@example.com')->firstOrFail();
    expect($user->isWaitlisted())->toBeTrue();

    $this->post('/login', ['login' => 'wait@example.com', 'password' => 'password'])->assertSessionHasErrors('login');
    $this->assertGuest();

    $user->approve();

    expect($user->fresh()->isWaitlisted())->toBeFalse();
    Notification::assertSentTo($user, AccountApproved::class);

    $this->post('/login', ['login' => 'wait@example.com', 'password' => 'password']);
    $this->assertAuthenticatedAs($user);
});

test('email-code sign-ups also wait on the list when approval is on', function () {
    authSetting(Features::REGISTRATION, true);
    authSetting(Features::REGISTRATION_APPROVAL, true);

    $code = emailedCode('later@example.com', 'Later');

    $this->post(route('magic.confirm'), ['email' => 'later@example.com', 'code' => $code])
        ->assertRedirect(route('login'))
        ->assertSessionHas('status');

    $this->assertGuest();
    expect(User::query()->where('email', 'later@example.com')->firstOrFail()->isWaitlisted())->toBeTrue();
});

test('turning passwords off leaves email codes as the only way in', function () {
    authSetting(Features::PASSWORD_LOGIN, false);
    authSetting(Features::REGISTRATION, true);
    User::factory()->create(['email' => 'pw@example.com', 'password' => Hash::make('password')]);

    $this->get(route('login'))->assertInertia(fn (Assert $page) => $page
        ->where('features.password_login', false)
        ->where('canResetPassword', false));

    $this->post('/login', ['login' => 'pw@example.com', 'password' => 'password'])->assertSessionHasErrors('login');
    $this->post('/register', [
        'name' => 'X', 'email' => 'x@example.com', 'password' => 'password', 'password_confirmation' => 'password',
    ])->assertSessionHasErrors('email');

    $this->assertGuest();
    $this->assertDatabaseMissing('users', ['email' => 'x@example.com']);
});

test('in production, email sign-in needs a real email provider and passwords stay on without one', function () {
    app()['env'] = 'production';
    authSetting(Features::PASSWORD_LOGIN, false);

    config(['mail.default' => 'log']);
    expect(Features::mailConfigured())->toBeFalse()
        ->and(Features::emailSignIn())->toBeFalse()
        ->and(Features::passwordSignIn())->toBeTrue()
        ->and(Features::module('magic_link'))->toBeFalse();

    config(['mail.default' => 'cloudflare', 'services.cloudflare_email.account_id' => '', 'services.cloudflare_email.token' => '']);
    expect(Features::mailConfigured())->toBeFalse();

    config(['services.cloudflare_email.account_id' => 'acc', 'services.cloudflare_email.token' => 'tok']);
    expect(Features::mailConfigured())->toBeTrue()
        ->and(Features::emailSignIn())->toBeTrue()
        ->and(Features::passwordSignIn())->toBeFalse();
});

test('maintenance mode shows its message at the top instead of a blank page', function () {
    authSetting('features.maintenance_mode', true);
    authSetting(Features::MAINTENANCE_MESSAGE, 'Back at 5pm.');

    $this->actingAs(User::factory()->create())
        ->get(route('dashboard'))
        ->assertStatus(503)
        ->assertInertia(fn (Assert $page) => $page
            ->component('auth/maintenance')
            ->where('message', 'Back at 5pm.')
            ->where('maintenanceMessage', 'Back at 5pm.')
            ->has('site.name'));

    auth()->logout();

    $this->get(route('login'))->assertOk()->assertInertia(fn (Assert $page) => $page->where('maintenanceMessage', 'Back at 5pm.'));
});

test('Cloudflare sends the whole message through its send_raw API', function () {
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => true, 'errors' => [], 'result' => ['message_id' => '<abc@example.com>', 'delivered' => ['to@example.com']]])]);
    config([
        'mail.default' => 'cloudflare',
        'mail.from' => ['address' => 'hello@example.com', 'name' => 'Site'],
        'services.cloudflare_email' => ['account_id' => 'acc123', 'token' => 'secret-token'],
    ]);

    Mail::raw('Hello there', fn ($message) => $message->to('to@example.com')->subject('Greetings'));

    Http::assertSent(function ($request) {
        return $request->url() === 'https://api.cloudflare.com/client/v4/accounts/acc123/email/sending/send_raw'
            && $request->hasHeader('Authorization', 'Bearer secret-token')
            && $request['from'] === 'hello@example.com'
            && $request['recipients'] === ['to@example.com']
            && str_contains($request['mime_message'], 'Subject: Greetings')
            && str_contains($request['mime_message'], 'Hello there');
    });
});

test('Cloudflare errors are reported instead of silently dropped', function () {
    Http::fake(['api.cloudflare.com/*' => Http::response(['success' => false, 'errors' => [['code' => 10204, 'message' => 'email.sending.error.email.sender_not_configured']]], 403)]);
    config(['mail.default' => 'cloudflare', 'services.cloudflare_email' => ['account_id' => 'acc', 'token' => 'tok']]);

    expect(fn () => Mail::raw('Hi', fn ($message) => $message->to('to@example.com')))
        ->toThrow(TransportException::class, 'sender_not_configured');
});
