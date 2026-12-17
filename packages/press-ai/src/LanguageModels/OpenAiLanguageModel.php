<?php

namespace Aioneris\PressAi\LanguageModels;

use JsonException;
use OpenAI\Contracts\ClientContract;
use OpenAI\Responses\Responses\Output\OutputMessage;
use OpenAI\Responses\Responses\Output\OutputMessageContentRefusal;
use Throwable;

/**
 * OpenAI through the openai-php client and the Responses API, with strict
 * structured output. Responses are not stored on OpenAI's side.
 */
final class OpenAiLanguageModel implements LanguageModel
{
    public function __construct(
        private readonly ClientContract $client,
        private readonly string $model,
        private readonly ?string $reasoningEffort = null,
    ) {}

    public function provider(): string
    {
        return 'openai';
    }

    public function model(): string
    {
        return $this->model;
    }

    public function generateJson(JsonRequest $request): JsonResult
    {
        $parameters = [
            'model' => $this->model,
            'instructions' => $request->system,
            'input' => $request->messages,
            'max_output_tokens' => $request->maxTokens,
            'store' => false,
            'text' => [
                'format' => [
                    'type' => 'json_schema',
                    'name' => $request->schemaName,
                    'schema' => $request->schema,
                    'strict' => true,
                ],
            ],
        ];

        if ($this->reasoningEffort !== null) {
            $parameters['reasoning'] = ['effort' => $this->reasoningEffort];
        }

        try {
            $response = $this->client->responses()->create($parameters);
        } catch (Throwable $e) {
            throw LanguageModelException::requestFailed($this->provider(), $e);
        }

        foreach ($response->output as $item) {
            if ($item instanceof OutputMessage) {
                foreach ($item->content as $content) {
                    if ($content instanceof OutputMessageContentRefusal) {
                        throw LanguageModelException::refused($this->provider());
                    }
                }
            }
        }

        if ($response->status === 'incomplete') {
            throw $response->incompleteDetails?->reason === 'content_filter'
                ? LanguageModelException::refused($this->provider(), 'content_filter')
                : LanguageModelException::truncated($this->provider());
        }

        if ($response->status !== 'completed') {
            throw LanguageModelException::invalidJson($this->provider());
        }

        try {
            $data = json_decode($response->outputText ?? '', true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw LanguageModelException::invalidJson($this->provider(), $e);
        }

        if (! is_array($data)) {
            throw LanguageModelException::invalidJson($this->provider());
        }

        $cached = $response->usage->inputTokensDetails->cachedTokens ?? 0;

        return new JsonResult(
            data: $data,
            provider: $this->provider(),
            model: $response->model,
            inputTokens: ($response->usage->inputTokens ?? 0) - $cached,
            outputTokens: $response->usage->outputTokens ?? 0,
            cachedInputTokens: $cached,
        );
    }
}
