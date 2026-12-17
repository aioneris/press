<?php

namespace Aioneris\PressAi;

use Aioneris\PressAi\LanguageModels\LanguageModelManager;
use Aioneris\PressAi\Pictures\Pictures;
use App\Models\Setting;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * The AI this site is connected to, as an administrator set it under
 * Website › Build with AI. Saved as settings (every setting value is
 * encrypted in the database) and laid over config/press-ai.php, so what is
 * saved in the admin wins over .env.
 *
 * Keys are write-only: the admin can replace or remove one, never read it
 * back. Nothing here is sent anywhere but to the provider chosen.
 */
final class Connection
{
    public const PROVIDERS = [
        'anthropic' => 'Anthropic (Claude)',
        'openai' => 'OpenAI',
        'compatible' => 'Private or self-hosted (OpenAI-compatible)',
    ];

    /** Setting key => config key it overrides. */
    private const MAP = [
        'press_ai.provider' => 'press-ai.provider',
        'press_ai.anthropic.api_key' => 'press-ai.providers.anthropic.api_key',
        'press_ai.anthropic.model' => 'press-ai.providers.anthropic.model',
        'press_ai.openai.api_key' => 'press-ai.providers.openai.api_key',
        'press_ai.openai.model' => 'press-ai.providers.openai.model',
        'press_ai.compatible.base_url' => 'press-ai.providers.compatible.base_url',
        'press_ai.compatible.api_key' => 'press-ai.providers.compatible.api_key',
        'press_ai.compatible.model' => 'press-ai.providers.compatible.model',
        'press_ai.pictures.source' => 'press-ai.pictures.source',
        'press_ai.pexels.api_key' => 'press-ai.pictures.pexels.api_key',
    ];

    /** Settings that hold secrets: never shown, only replaced or removed. */
    public const SECRETS = [
        'press_ai.anthropic.api_key',
        'press_ai.openai.api_key',
        'press_ai.compatible.api_key',
        'press_ai.pexels.api_key',
    ];

    /** config('press-ai') as .env made it, before anything saved was laid over it. */
    private static ?array $base = null;

    /**
     * Lay the saved connection over the configuration.
     */
    public static function apply(): void
    {
        // Start again from .env, so a key removed in the admin stops being used at once.
        self::$base === null ? self::$base = (array) config('press-ai') : config(['press-ai' => self::$base]);

        try {
            if (! Schema::hasTable('settings')) {
                return;
            }

            foreach (self::MAP as $setting => $config) {
                $value = Setting::getValue($setting);

                if (filled($value)) {
                    config([$config => (string) $value]);
                }
            }
        } catch (Throwable) {
            // No database yet (installing, building assets): .env alone.
            return;
        }

        // Generated pictures are made with the OpenAI key, wherever it was set.
        if (filled($key = config('press-ai.providers.openai.api_key'))) {
            config(['press-ai.pictures.openai.api_key' => $key]);
        }

        app(LanguageModelManager::class)->forgetDrivers();
    }

    /**
     * What the admin form starts with. Secrets show only whether one is set.
     *
     * @return array<string, mixed>
     */
    public static function form(): array
    {
        $provider = (string) config('press-ai.provider');

        return [
            'provider' => array_key_exists($provider, self::PROVIDERS) ? $provider : 'anthropic',
            'anthropic_model' => config('press-ai.providers.anthropic.model'),
            'openai_model' => config('press-ai.providers.openai.model'),
            'compatible_base_url' => config('press-ai.providers.compatible.base_url'),
            'compatible_model' => config('press-ai.providers.compatible.model'),
            'pictures' => app(Pictures::class)->default(),
            // Secrets are typed in again to change them; empty keeps the one saved.
            'anthropic_api_key' => null,
            'openai_api_key' => null,
            'compatible_api_key' => null,
            'pexels_api_key' => null,
        ];
    }

    /**
     * Save the admin form. An empty secret keeps the one saved; $forget
     * lists secrets to remove.
     *
     * @param  array<string, mixed>  $data
     * @param  list<string>  $forget  Setting keys from SECRETS.
     */
    public static function save(array $data, array $forget = []): void
    {
        $values = [
            'press_ai.provider' => $data['provider'] ?? null,
            'press_ai.anthropic.model' => $data['anthropic_model'] ?? null,
            'press_ai.openai.model' => $data['openai_model'] ?? null,
            'press_ai.compatible.base_url' => $data['compatible_base_url'] ?? null,
            'press_ai.compatible.model' => $data['compatible_model'] ?? null,
            'press_ai.pictures.source' => $data['pictures'] ?? null,
        ];

        foreach ($values as $key => $value) {
            self::put($key, $value);
        }

        foreach ([
            'press_ai.anthropic.api_key' => $data['anthropic_api_key'] ?? null,
            'press_ai.openai.api_key' => $data['openai_api_key'] ?? null,
            'press_ai.compatible.api_key' => $data['compatible_api_key'] ?? null,
            'press_ai.pexels.api_key' => $data['pexels_api_key'] ?? null,
        ] as $key => $secret) {
            if (in_array($key, $forget, true)) {
                self::put($key, null);
            } elseif (filled($secret)) {
                self::put($key, trim((string) $secret));
            }
        }

        self::apply();
    }

    /**
     * Whether a key is saved in the admin for a secret setting.
     */
    public static function hasSaved(string $secret): bool
    {
        return filled(Setting::getValue($secret));
    }

    /**
     * What the page shows about the provider in use. Never a key.
     *
     * @return array{provider: string, label: string, model: ?string, key_set: bool, address: ?string}
     */
    public static function summary(): array
    {
        $provider = (string) config('press-ai.provider');
        $config = (array) config("press-ai.providers.{$provider}", []);

        return [
            'provider' => $provider,
            'label' => self::PROVIDERS[$provider] ?? $provider,
            'model' => filled($config['model'] ?? null) ? (string) $config['model'] : null,
            'key_set' => filled($config['api_key'] ?? null),
            'address' => $provider === 'compatible' && filled($config['base_url'] ?? null) ? (string) $config['base_url'] : null,
        ];
    }

    /**
     * Forget the .env snapshot (tests change config between applications).
     */
    public static function flush(): void
    {
        self::$base = null;
    }

    private static function put(string $key, mixed $value): void
    {
        if (blank($value)) {
            Setting::query()->where('key', $key)->first()?->delete();

            return;
        }

        Setting::query()->updateOrCreate(
            ['key' => $key],
            ['value' => (string) $value, 'type' => 'string', 'group' => 'press_ai'],
        );
    }
}
