<?php

return [
    'siteSettings' => [
        'site.name' => ['value' => 'Press by C', 'type' => 'string'],
        'site.url' => ['value' => 'pressbyc.com', 'type' => 'string'],
        'site.description' => ['value' => 'Press by C is a flexible website platform for businesses, portfolios, products and personal sites.', 'type' => 'string'],
        'site.logo' => ['value' => 'logos/logo.png', 'type' => 'string'],
        'site.timezone' => ['value' => 'UTC', 'type' => 'string'],
        'site.language' => ['value' => 'en', 'type' => 'string'],
        // A fresh install opens the setup wizard once (Filament\Pages\SetUp).
        'site.setup_completed' => ['value' => false, 'type' => 'boolean'],
    ],

    'socialProviders' => [
        'social.github.client_id' => ['value' => '', 'type' => 'string'],
        'social.github.client_secret' => ['value' => '', 'type' => 'string'],
        'social.github.redirect_uri' => ['value' => '/auth/github/callback', 'type' => 'string'],

        'social.google.client_id' => ['value' => '', 'type' => 'string'],
        'social.google.client_secret' => ['value' => '', 'type' => 'string'],
        'social.google.redirect_uri' => ['value' => '/auth/google/callback', 'type' => 'string'],
    ],

    'paymentGateways' => [
        'payments.currency' => ['value' => 'USD', 'type' => 'string'],
        'payments.stripe.enabled' => ['value' => true, 'type' => 'boolean'],
        'payments.paystack.enabled' => ['value' => false, 'type' => 'boolean'],
        'payments.paystack.public_key' => ['value' => '', 'type' => 'string'],
        'payments.paystack.secret_key' => ['value' => '', 'type' => 'string'],
        'payments.stripe.public_key' => ['value' => 'pk_test_xxx', 'type' => 'string'],
        'payments.stripe.secret_key' => ['value' => 'sk_test_xxx', 'type' => 'string'],
        'payments.stripe.webhook_secret' => ['value' => 'whsec_xxx', 'type' => 'string'],
    ],

    // Where media uploads are stored (Site Settings > Storage).
    'storageSettings' => [
        'storage.cloud_enabled' => ['value' => false, 'type' => 'boolean'],
        'storage.provider' => ['value' => 'r2', 'type' => 'string'],
    ],

    // Errors sent to a Zinalog server (Site Settings > Error logging).
    'loggingSettings' => [
        'logging.zinalog.enabled' => ['value' => false, 'type' => 'boolean'],
        'logging.zinalog.url' => ['value' => '', 'type' => 'string'],
        'logging.zinalog.api_key' => ['value' => '', 'type' => 'string'],
        'logging.zinalog.service' => ['value' => '', 'type' => 'string'],
        'logging.zinalog.level' => ['value' => 'error', 'type' => 'string'],
    ],

    'featuresSettings' => [
        'features.enable_registration' => ['value' => true, 'type' => 'boolean'],
        'features.enable_email_verification' => ['value' => false, 'type' => 'boolean'],
        'features.enable_two_factor_auth' => ['value' => true, 'type' => 'boolean'],
        'features.email_sending' => ['value' => false, 'type' => 'boolean'],
        'features.enable_confirm_password' => ['value' => true, 'type' => 'boolean'],
        'features.maintenance_mode' => ['value' => false, 'type' => 'boolean'],
        'features.social_login' => ['value' => true, 'type' => 'boolean'],
        'features.magic_link' => ['value' => true, 'type' => 'boolean'],
        'features.password_login' => ['value' => true, 'type' => 'boolean'],
        'features.registration_approval' => ['value' => false, 'type' => 'boolean'],
        'features.billing' => ['value' => true, 'type' => 'boolean'],
        'features.blog' => ['value' => true, 'type' => 'boolean'],
        'features.newsletter' => ['value' => false, 'type' => 'boolean'],
        'features.contact_forms' => ['value' => true, 'type' => 'boolean'],
        'features.public_search' => ['value' => true, 'type' => 'boolean'],
        'features.dark_mode' => ['value' => true, 'type' => 'boolean'],
        'features.analytics' => ['value' => true, 'type' => 'boolean'],
        'features.member_accounts' => ['value' => true, 'type' => 'boolean'],
    ],

    'emailSettings' => [
        'email.client_name' => ['value' => 'resend',   'type' => 'string'],
        'email.resend.api_key' => ['value' => 're_send_api_key', 'type' => 'string'],
        'email.mailgun.api_key' => ['value' => 'mail_gun_key', 'type' => 'string'],
        'email.mailgun.endpoint' => ['value' => 'api.mailgun.net', 'type' => 'string'],
        'email.from.address' => ['value' => 'onboarding@resend.dev', 'type' => 'string'],
        'email.postmark.api_key' => ['value' => 'post_mark_key', 'type' => 'string'],
    ],

];
