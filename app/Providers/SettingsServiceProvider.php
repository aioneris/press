<?php

namespace App\Providers;

use App\Models\Setting;
use App\Monitoring\Zinalog\Zinalog;
use App\Monitoring\Zinalog\ZinalogHandler;
use App\Monitoring\Zinalog\ZinalogSettings;
use App\Monitoring\Zinalog\ZinalogSubscriber;
use App\Services\LoadBillingConfig;
use App\Services\LoadEmailConfig;
use App\Services\LoadOAuthConfig;
use App\Services\Media\MediaStorage;
use App\Support\SiteLanguages;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Log\Logger as LogChannel;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\ServiceProvider;
use Monolog\Logger;
use Throwable;

/**
 * Class SettingsServiceProvider.
 */
class SettingsServiceProvider extends ServiceProvider
{
    use LoadBillingConfig, LoadEmailConfig, LoadOAuthConfig;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(Zinalog::class);
    }

    /**
     * Bootstrap settings and share them with the application.
     */
    public function boot(): void
    {
        $this->addZinalogToLog();

        // A migration may change settings without the model, so their cache
        // starts again once migrations have run.
        Event::listen(MigrationsEnded::class, function (): void {
            try {
                Setting::forgetCache();
            } catch (Throwable) {
                // Nothing cached yet: the cache table may not exist.
            }
        });

        // Defer logic until app is fully booted
        $this->app->booted(function () {
            // Only proceed if the 'settings' table exists
            if (! Setting::tableExists()) {
                return;
            }

            // First, so an error in the settings below is sent too.
            ZinalogSettings::apply();

            // Set the application locale from settings. Only a known language
            // is used: anything else (a hand-edited or imported value) falls
            // back to English rather than failing every request.
            $language = Setting::getValue('site.language', SiteLanguages::FALLBACK);
            App::setLocale(SiteLanguages::supports($language) ? $language : SiteLanguages::FALLBACK);

            $this->loadBillingConfig();
            $this->loadOAuthConfig();
            $this->loadEmailConfig();

            // Media uploads go to the bucket set up in Site Settings > Storage.
            app(MediaStorage::class)->apply();
        });
    }

    /**
     * Errors also go to the Zinalog server set up in Site Settings > Error
     * logging, whichever log channel is the default. Nothing is sent while
     * it is off.
     */
    private function addZinalogToLog(): void
    {
        $channel = Log::channel();
        $logger = $channel instanceof LogChannel ? $channel->getLogger() : null;

        if ($logger instanceof Logger) {
            $logger->pushHandler(new ZinalogHandler($this->app->make(Zinalog::class)));
        }

        Event::subscribe(ZinalogSubscriber::class);
    }
}
