<?php

use App\Filament\Pages\SiteSettings;
use App\Models\Setting;
use App\Models\User;
use App\Monitoring\Zinalog\Redactor;
use App\Monitoring\Zinalog\Zinalog;
use App\Monitoring\Zinalog\ZinalogSettings;
use Filament\Notifications\Notification;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Http\Client\Request;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Livewire\Livewire;

/*
 * Error logging to a Zinalog server, set up in Site Settings.
 */

function saveZinalog(array $values = []): void
{
    $values += [
        ZinalogSettings::ENABLED => 'true',
        ZinalogSettings::URL => 'https://zinalog.test',
        ZinalogSettings::API_KEY => 'zl_key',
        ZinalogSettings::SERVICE => 'my-site',
        ZinalogSettings::LEVEL => 'error',
    ];

    foreach ($values as $key => $value) {
        Setting::updateOrCreate(['key' => $key], ['value' => $value, 'type' => 'string', 'group' => 'logging']);
    }

    ZinalogSettings::apply();
}

function fakeZinalog(mixed $response = null): void
{
    Http::fake(['zinalog.test/*' => $response ?? Http::response(['status' => 'logged'])]);
}

beforeEach(function () {
    config(['zinalog.pause_store' => 'array', 'zinalog.retries' => 0]);
    Cache::store('array')->clear();
});

test('a reported exception is sent with the saved settings', function () {
    saveZinalog();
    fakeZinalog();

    report(new RuntimeException('Payment failed for ada@example.com'));

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->url() === 'https://zinalog.test/api/logs'
        && $request->hasHeader('Authorization', 'Bearer zl_key')
        && $request['message'] === 'Payment failed for [email]'
        && $request['level'] === 'error'
        && $request['service'] === 'my-site'
        && $request['metadata']['exception_class'] === RuntimeException::class
        && str_contains($request['stack'], 'ZinalogTest.php'));
});

test('nothing is sent while it is off', function () {
    saveZinalog([ZinalogSettings::ENABLED => 'false']);
    fakeZinalog();

    Log::error('Quiet');

    Http::assertNothingSent();
});

test('only the chosen level and above is sent', function () {
    saveZinalog();
    fakeZinalog();

    Log::warning('Not this');
    Http::assertNothingSent();

    saveZinalog([ZinalogSettings::LEVEL => 'warning']);
    Log::warning('This');
    Log::critical('And this');

    expect(Http::recorded()->map(fn ($pair) => [$pair[0]['message'], $pair[0]['level']])->all())
        ->toBe([['This', 'warning'], ['And this', 'error']]);
});

test('an empty name falls back to the website domain, and a pasted API address works', function () {
    Setting::updateOrCreate(['key' => 'site.url'], ['value' => 'shop.example.com', 'type' => 'string', 'group' => 'siteSettings']);
    saveZinalog([ZinalogSettings::SERVICE => '', ZinalogSettings::URL => 'https://zinalog.test/api/logs/']);

    expect(config('zinalog.service'))->toBe('shop.example.com')
        ->and(config('zinalog.url'))->toBe('https://zinalog.test');
});

test('a failure never reaches the caller and pauses sending until the key changes', function () {
    saveZinalog();
    fakeZinalog(Http::response(['error' => 'Invalid API key'], 401));

    Log::error('One');
    Log::error('Two');
    Http::assertSentCount(1);

    saveZinalog([ZinalogSettings::API_KEY => 'zl_other']);
    Log::error('Three');
    Http::assertSentCount(2);
});

test('an unreachable server never reaches the caller', function () {
    saveZinalog();
    Http::fake(['zinalog.test/*' => Http::failedConnection()]);

    Log::error('One');
    Log::error('Two');

    Http::assertSentCount(1);
});

test('events held during a web request are sent once, with repeats counted', function () {
    saveZinalog();
    fakeZinalog();
    $zinalog = app(Zinalog::class);
    $event = ['message' => 'Same', 'level' => 'error', 'service' => 'my-site', 'metadata' => []];

    $zinalog->hold($event);
    $zinalog->hold($event);
    Http::assertNothingSent();

    app()->terminate();
    $zinalog->flush();

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request['metadata']['repeats'] === 1);
});

test('the request is described without its query string or link tokens', function () {
    saveZinalog();
    fakeZinalog();
    Route::get('/zinalog-test/{page}/{token}', fn () => throw new RuntimeException('Broken'));
    $user = User::factory()->create();

    $this->actingAs($user)->get('/zinalog-test/about/opensesame?code=123456')->assertServerError();

    Http::assertSent(fn (Request $request) => $request['metadata']['request']['path'] === '/zinalog-test/about/[redacted]'
        && $request['metadata']['user_id'] === $user->getKey()
        && ! str_contains($request->body(), 'opensesame')
        && ! str_contains($request->body(), '123456'));
});

test('a queued job is named, and forgotten on the next loop', function () {
    saveZinalog();
    fakeZinalog();
    $job = Mockery::mock(Job::class, ['resolveName' => 'App\Jobs\Publish', 'getQueue' => 'default', 'attempts' => 2, 'payload' => []]);

    event(new JobProcessing('database', $job));
    Log::error('In the job');
    event(new Looping('database', 'default'));
    Log::error('After it');

    $metadata = Http::recorded()->map(fn ($pair) => $pair[0]['metadata']['job'] ?? null)->all();
    expect($metadata)->toBe([['name' => 'App\Jobs\Publish', 'queue' => 'default', 'attempt' => 2], null]);
});

test('a worker picks up settings saved after it started', function () {
    saveZinalog([ZinalogSettings::ENABLED => 'false']);
    Setting::query()->where('key', ZinalogSettings::ENABLED)->first()->update(['value' => 'true']);
    expect(config('zinalog.enabled'))->toBeFalse();

    event(new JobProcessing('database', Mockery::mock(Job::class, ['resolveName' => 'Job', 'getQueue' => 'default', 'attempts' => 1, 'payload' => []])));

    expect(config('zinalog.enabled'))->toBeTrue();
});

test('secrets and personal details are removed', function (string $text, string $clean) {
    expect(app(Redactor::class)->string($text))->toBe($clean);
})->with([
    ['Bearer abcdefghijklmnop1234', 'Bearer [redacted]'],
    ['key sk_live_abcdefghijkl123', 'key [redacted-key]'],
    ['key sk-ant-api03-abcdefghijklmnop', 'key [redacted-key]'],
    ['password=hunter2 rest', 'password=[redacted] rest'],
    ['https://user:pass@example.com/x', 'https://[redacted]@example.com/x'],
    ['card 4242 4242 4242 4242', 'card [card]'],
    ['The Basic plan is full', 'The Basic plan is full'],
    ["broken \xB1 text", 'broken ? text'],
]);

test('sensitive context is removed and models are named only', function () {
    $user = User::factory()->create();

    expect(app(Redactor::class)->array(['api_key' => 'x', 'nested' => ['userPassword' => 'y', 'id' => 5], 'user' => $user]))
        ->toBe(['api_key' => '[redacted]', 'nested' => ['userPassword' => '[redacted]', 'id' => 5], 'user' => 'User#'.$user->getKey()]);
});

describe('Site Settings', function () {
    beforeEach(function () {
        $this->seed();
        Gate::before(fn () => true);
        $this->actingAs(User::factory()->create());
    });

    test('the details are saved encrypted and take effect', function () {
        Livewire::test(SiteSettings::class)
            ->assertSchemaStateSet(['data.logging.zinalog.enabled' => false, 'data.logging.zinalog.level' => 'error'])
            ->set('data.logging.zinalog.enabled', true)
            ->set('data.logging.zinalog.url', 'https://zinalog.test')
            ->set('data.logging.zinalog.api_key', 'zl_saved')
            ->call('submit')
            ->assertHasNoErrors();

        expect(DB::table('settings')->where('key', ZinalogSettings::API_KEY)->value('value'))->not->toContain('zl_saved');

        ZinalogSettings::apply();
        fakeZinalog();
        Log::error('Saved');

        Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer zl_saved'));
    });

    test('the address and key are required only when it is on', function () {
        Livewire::test(SiteSettings::class)
            ->set('data.logging.zinalog.enabled', true)
            ->call('submit')
            ->assertHasErrors(['data.logging.zinalog.url', 'data.logging.zinalog.api_key'])
            ->set('data.logging.zinalog.enabled', false)
            ->call('submit')
            ->assertHasNoErrors();
    });

    test('the test button tries the details on the form', function (int $status, array $body, string $title) {
        fakeZinalog(Http::response($body, $status));

        Livewire::test(SiteSettings::class)
            ->set('data.logging.zinalog.url', 'https://zinalog.test/')
            ->set('data.logging.zinalog.api_key', 'zl_unsaved')
            ->call('testZinalog')
            ->assertNotified($title);

        Http::assertSent(fn (Request $request) => $request->url() === 'https://zinalog.test/api/logs'
            && $request->hasHeader('Authorization', 'Bearer zl_unsaved'));
    })->with([
        'logged' => [200, ['status' => 'logged'], 'Zinalog logged the test error'],
        'another website' => [200, ['hello' => 'world'], 'Zinalog did not log the test error'],
        'redirect' => [301, [], 'Zinalog did not log the test error'],
        'bad key' => [401, ['error' => 'Invalid API key'], 'Zinalog did not log the test error'],
        'server error' => [500, [], 'Zinalog did not log the test error'],
    ]);

    test('a 403 says who refused and why', function (array|string $body, string $message, array $values = []) {
        fakeZinalog(Http::response($body, 403));

        Livewire::test(SiteSettings::class)
            ->set('data.logging.zinalog.url', 'https://zinalog.test')
            ->set('data.logging.zinalog.api_key', 'zl_unsaved')
            ->call('testZinalog')
            ->assertNotified(Notification::make()
                ->title('Zinalog did not log the test error')
                ->body(__("message.{$message}", $values))
                ->danger());
    })->with([
        'address not allowed' => [['error' => 'IP address 203.0.113.9 is not allowed for this API key'], 'zinalog_test_address_refused', ['ip' => '203.0.113.9']],
        'IPv6 address not allowed' => [['error' => 'IP address 2001:db8::42 is not allowed for this API key'], 'zinalog_test_address_refused', ['ip' => '2001:db8::42']],
        'address not known' => [['error' => 'IP address unknown is not allowed for this API key'], 'zinalog_test_address_unknown'],
        'not an address' => [['error' => 'IP address <b>x</b> is not allowed for this API key'], 'zinalog_test_forbidden'],
        'a firewall page' => ['<html>Attention Required! | Cloudflare</html>', 'zinalog_test_forbidden'],
    ]);

    test('the test button needs an address and a key', function () {
        Http::fake();

        Livewire::test(SiteSettings::class)->call('testZinalog')->assertNotified('Enter the server address and API key first');

        Http::assertNothingSent();
    });
});
