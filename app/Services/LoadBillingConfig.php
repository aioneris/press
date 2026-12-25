<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Config;

/**
 * Loads payment gateway configuration (Stripe, Paystack, currency) from
 * Site Settings, so nothing has to be set in the environment.
 */
trait LoadBillingConfig
{
    public function loadBillingConfig(): void
    {
        if (! Setting::tableExists()) {
            return;
        }

        $configMap = [
            'payments.stripe.public_key' => 'services.stripe.public',
            'payments.stripe.secret_key' => 'services.stripe.secret',
            'payments.stripe.webhook_secret' => 'services.stripe.webhook_secret',
            'payments.paystack.public_key' => 'services.paystack.public',
            'payments.paystack.secret_key' => 'services.paystack.secret',
            // One billing currency for every gateway.
            'payments.currency' => ['services.stripe.currency', 'services.paystack.currency'],
        ];

        foreach ($configMap as $settingKey => $configKeys) {
            $value = Setting::getValue($settingKey);

            if (filled($value)) {
                foreach ((array) $configKeys as $configKey) {
                    Config::set($configKey, $value);
                }
            }
        }
    }
}
