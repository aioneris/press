<?php

namespace Chikaima\PressAi\LanguageModels;

use Anthropic\Client as AnthropicClient;
use GuzzleHttp\Client as GuzzleClient;
use Illuminate\Support\Manager;
use Illuminate\Support\Str;
use OpenAI;

/**
 * Builds the configured provider (config/press-ai.php). Use driver() for the
 * default one, or driver('anthropic') / driver('openai') / driver('compatible')
 * for a specific one.
 *
 * @method LanguageModel driver(?string $driver = null)
 */
class LanguageModelManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('press-ai.provider', 'anthropic');
    }

    protected function createAnthropicDriver(): LanguageModel
    {
        $config = (array) $this->config->get('press-ai.providers.anthropic', []);

        $client = new AnthropicClient(
            apiKey: filled($config['api_key'] ?? null) ? $config['api_key'] : null,
            requestOptions: ['transporter' => $this->http(), 'maxRetries' => 2],
        );

        return new AnthropicLanguageModel(
            client: $client,
            model: (string) ($config['model'] ?? 'claude-opus-5-5'),
            effort: (string) ($config['effort'] ?? 'medium'),
            fallbacks: (bool) ($config['fallbacks'] ?? true),
        );
    }

    protected function createOpenaiDriver(): LanguageModel
    {
        $config = (array) $this->config->get('press-ai.providers.openai', []);

        if (blank($config['api_key'] ?? null)) {
            throw LanguageModelException::notConfigured('openai', 'OPENAI_API_KEY');
        }

        if (blank($config['model'] ?? null)) {
            throw LanguageModelException::notConfigured('openai', 'PRESS_AI_OPENAI_MODEL');
        }

        $client = OpenAI::factory()
            ->withApiKey($config['api_key'])
            ->withOrganization(filled($config['organization'] ?? null) ? $config['organization'] : null)
            ->withProject(filled($config['project'] ?? null) ? $config['project'] : null)
            ->withHttpClient($this->http())
            ->make();

        return new OpenAiLanguageModel(
            client: $client,
            model: (string) $config['model'],
            reasoningEffort: filled($config['reasoning_effort'] ?? null) ? (string) $config['reasoning_effort'] : null,
        );
    }

    /**
     * A private or self-hosted model: only the address you give is called.
     */
    protected function createCompatibleDriver(): LanguageModel
    {
        $config = (array) $this->config->get('press-ai.providers.compatible', []);

        if (blank($config['base_url'] ?? null)) {
            throw LanguageModelException::notConfigured('compatible', 'the server address (PRESS_AI_COMPATIBLE_URL)');
        }

        if (blank($config['model'] ?? null)) {
            throw LanguageModelException::notConfigured('compatible', 'the model (PRESS_AI_COMPATIBLE_MODEL)');
        }

        $client = OpenAI::factory()
            // Self-hosted servers often need no key; the client still sends one.
            ->withApiKey(filled($config['api_key'] ?? null) ? (string) $config['api_key'] : 'none')
            ->withBaseUri(rtrim((string) $config['base_url'], '/'))
            ->withHttpClient($this->http())
            ->make();

        return new CompatibleLanguageModel(client: $client, model: (string) $config['model']);
    }

    /**
     * @param  string  $driver
     */
    protected function createDriver($driver): mixed
    {
        if (! isset($this->customCreators[$driver]) && ! method_exists($this, 'create'.Str::studly($driver).'Driver')) {
            throw LanguageModelException::unknownProvider($driver);
        }

        return parent::createDriver($driver);
    }

    private function http(): GuzzleClient
    {
        return new GuzzleClient(['timeout' => (int) $this->config->get('press-ai.timeout', 600)]);
    }
}
