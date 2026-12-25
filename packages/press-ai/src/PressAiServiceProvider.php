<?php

namespace Aioneris\PressAi;

use Aioneris\PressAi\Console\BuildCommand;
use Aioneris\PressAi\Console\CheckCommand;
use Aioneris\PressAi\Filament\Pages\BuildWithAi;
use Aioneris\PressAi\LanguageModels\LanguageModel;
use Aioneris\PressAi\LanguageModels\LanguageModelManager;
use App\Extensions\AdminPanelExtensions;
use Filament\Panel;
use Illuminate\Support\ServiceProvider;

/**
 * Build a website with AI, using the site owner's own provider and key
 * (or a model they run themselves). Adds Publish › Build with AI to the
 * admin, and the press-ai:check and press-ai:build commands.
 */
class PressAiServiceProvider extends ServiceProvider
{
    /** Entitlement name a plan must include (see App\Extensions\Entitlements). */
    public const FEATURE = 'ai_builder';

    /** Queue connection created for site building when the app has none of that name. */
    public const QUEUE_CONNECTION = 'press-ai';

    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/press-ai.php', 'press-ai');

        $this->app->singleton(LanguageModelManager::class);
        $this->app->bind(LanguageModel::class, fn ($app) => $app->make(LanguageModelManager::class)->driver());

        // In place before Filament builds the admin panel.
        $this->app->make(AdminPanelExtensions::class)->extend(
            fn (Panel $panel) => $panel->pages([BuildWithAi::class]),
        );
    }

    public function boot(): void
    {
        // The connection saved under Publish › Build with AI, over .env.
        Connection::flush();
        Connection::apply();

        $this->defineQueueConnection();

        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadViewsFrom(__DIR__.'/../resources/views', 'press-ai');

        if ($this->app->runningInConsole()) {
            $this->commands([BuildCommand::class, CheckCommand::class]);
        }

        $this->publishes([__DIR__.'/../config/press-ai.php' => config_path('press-ai.php')], 'press-ai-config');
    }

    /**
     * A copy of the default queue connection whose retry window outlasts the
     * job, so a site that takes minutes is never started a second time.
     */
    private function defineQueueConnection(): void
    {
        $config = $this->app['config'];
        $key = 'queue.connections.'.self::QUEUE_CONNECTION;

        if ($config->get('press-ai.queue.connection') !== self::QUEUE_CONNECTION || $config->has($key)) {
            return;
        }

        $base = (array) $config->get('queue.connections.'.$config->get('queue.default'), ['driver' => 'sync']);

        $config->set($key, [
            ...$base,
            'queue' => $config->get('press-ai.queue.name'),
            'retry_after' => (int) $config->get('press-ai.queue.timeout', 1800) + 120,
            'after_commit' => true,
        ]);
    }
}
