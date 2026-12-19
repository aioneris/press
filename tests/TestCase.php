<?php

namespace Tests;

use App\Services\Mail\MailDeliveryTest;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Illuminate\Support\Facades\Http;

/**
 * Class TestCase.
 */
abstract class TestCase extends BaseTestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Tests never reach the internet: a request no test faked fails
        // straight away instead of waiting on a real server. Local
        // addresses stay open for the SSR render server.
        Http::preventStrayRequests();
        Http::allowStrayRequests(['http://127.0.0.1:*', 'http://localhost:*']);
    }

    /**
     * Switching accounts inside a test stands for another browser, so the
     * password check of the previous account must not sign this one out.
     */
    public function actingAs(Authenticatable $user, $guard = null)
    {
        $this->app['session']->forget('password_hash_'.($guard ?? config('auth.defaults.guard')));

        return parent::actingAs($user, $guard);
    }

    /**
     * Record a passed test email for the current mail settings, which
     * email verification needs before it takes effect.
     */
    protected function markMailDeliveryTested(): void
    {
        app(MailDeliveryTest::class)->recordPass();
    }
}
