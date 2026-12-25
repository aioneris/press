<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;

/**
 * Loads mail transport configuration from persisted settings.
 */
trait LoadEmailConfig
{
    /**
     * Load email service configuration dynamically from database.
     */
    public function loadEmailConfig(): void
    {
        if (! Setting::tableExists()) {
            return;
        }

        if (! Setting::getBooleanValue('features.email_sending', false)) {
            return;
        }

        // Retrieve common settings
        $client = Setting::getValue('email.client_name');
        $from = Setting::getValue('email.from.address', 'no-reply@example.com');
        $siteName = Setting::getValue('site.name', 'Press by C');
        $domain = $this->mailDomainFromAddress($from);

        // Silent warning message
        if (! $from || ! $client || ! $domain) {
            Log::warning('Email config not fully set:', [
                'client' => $client,
                'from' => $from,
            ]);
        }

        // Apply global "from" configuration
        Config::set('mail.from.address', $from);
        Config::set('mail.from.name', $siteName);

        // Build client-specific configuration
        switch ($client) {
            case 'mailgun':
                Config::set('services.mailgun.domain', $domain);
                Config::set('services.mailgun.secret', Setting::getValue('email.mailgun.api_key'));
                Config::set('services.mailgun.endpoint', 'api.eu.mailgun.net');
                Config::set('mail.default', 'mailgun');
                break;

            case 'resend':
                Config::set('services.resend.key', Setting::getValue('email.resend.api_key'));
                Config::set('mail.default', 'resend');
                break;

            case 'cloudflare':
                Config::set('services.cloudflare_email.account_id', Setting::getValue('email.cloudflare.account_id'));
                Config::set('services.cloudflare_email.token', Setting::getValue('email.cloudflare.api_token'));
                Config::set('mail.default', 'cloudflare');
                break;

            case 'postmark':
                Config::set('services.postmark.token', Setting::getValue('email.postmark.api_key'));
                Config::set('mail.default', 'postmark');
                break;

            case 'log':
            default:
                Config::set('mail.default', 'log');
                break;
        }
    }

    private function mailDomainFromAddress(?string $from): ?string
    {
        if (! $from || ! filter_var($from, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return str($from)->after('@')->value();
    }
}
