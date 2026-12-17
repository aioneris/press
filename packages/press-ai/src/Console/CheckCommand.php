<?php

namespace Aioneris\PressAi\Console;

use Aioneris\PressAi\LanguageModels\JsonRequest;
use Aioneris\PressAi\LanguageModels\LanguageModelException;
use Aioneris\PressAi\LanguageModels\LanguageModelManager;
use Illuminate\Console\Command;

class CheckCommand extends Command
{
    protected $signature = 'press-ai:check';

    protected $description = 'Check that the AI provider answers (one small request)';

    public function handle(LanguageModelManager $models): int
    {
        $provider = (string) config('press-ai.provider');
        $this->components->twoColumnDetail('Provider', $provider);
        $this->components->twoColumnDetail('Model', (string) (config("press-ai.providers.{$provider}.model") ?? 'not set'));
        // Whether a key is set, never the key.
        $this->components->twoColumnDetail('API key', filled(config("press-ai.providers.{$provider}.api_key")) ? 'set' : 'not set');

        try {
            $result = $models->driver()->generateJson(new JsonRequest(
                system: 'You check that a connection works. Answer with the JSON asked for.',
                messages: [['role' => 'user', 'content' => 'Reply with ok set to true and a five-word greeting for a website owner.']],
                schemaName: 'connection_check',
                schema: [
                    'type' => 'object',
                    'properties' => ['ok' => ['type' => 'boolean'], 'greeting' => ['type' => 'string']],
                    'required' => ['ok', 'greeting'],
                    'additionalProperties' => false,
                ],
                maxTokens: 2000,
            ));
        } catch (LanguageModelException $e) {
            $this->components->error('The AI provider did not answer: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->components->info(sprintf(
            'Connected to %s: “%s” (%d input and %d output tokens).',
            $result->model,
            (string) ($result->data['greeting'] ?? ''),
            $result->inputTokens + $result->cachedInputTokens,
            $result->outputTokens,
        ));

        return self::SUCCESS;
    }
}
