<?php

use App\Support\Features;

/*
 * The routes the front end may call by name with route(). Every page sends
 * this list to the browser, so it holds only these: the admin and internal
 * routes stay out of every visitor's page (about 25 KB less on
 * each one). tests/Feature/Website/ZiggyRoutesTest.php fails when the front
 * end calls a route that is not here: add it below.
 */
return [
    'only' => [
        'home',
        'dashboard',
        'login',
        'logout',
        'register',
        'password.request',
        'password.email',
        'password.confirm',
        'verification.send',
        'two-factor.login.store',
        'magic.send',
        'magic.confirm',
        // Sign in with GitHub, Google and the like.
        ...array_map(fn (string $provider): string => "{$provider}.login", Features::SOCIAL_PROVIDERS),
        'subscribe',
        'pricing.show',
        'checkout.show',
        'billing.paystack.initialize',
        'billing.payments.store',
        'billing.payments.sent',
        'billing.payments.cancel',
        'subscriptions.index',
        'subscriptions.show',
        'subscriptions.swap-plan',
        'subscriptions.cancel',
        'subscriptions.invoices',
        'settings.profile.edit',
        'settings.profile.update',
        'settings.profile.destroy',
        'settings.password.edit',
        'settings.security.edit',
        'password.update',
        'two-factor.enable',
        'two-factor.confirm',
        'two-factor.disable',
        'website.search',
        'website.docs-search',
    ],
];
