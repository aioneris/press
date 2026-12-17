<?php

namespace Aioneris\PressAi\LanguageModels;

use JsonException;
use OpenAI\Contracts\ClientContract;
use Throwable;

/**
 * A private or self-hosted model behind an OpenAI-compatible Chat
 * Completions API: Ollama, vLLM, LM Studio, LocalAI or a gateway inside
 * your own network. Nothing goes anywhere but the address you give, so a
 * site can be built without its description leaving your infrastructure.
 *
 * Asks for structured output (response_format json_schema). Servers that
 * ignore it still work when the model answers with JSON, optionally in a
 * ```json fence.
 */
final class CompatibleLanguageModel implements LanguageModel
{
    public function __construct(
        private readonly ClientContract $client,
        private readonly string $model,
    ) {}

    public function provider(): string
    {
        return 'compatible';
    }

    public function model(): string
    {
        return $this->model;
    }

    public function generateJson(JsonRequest $request): JsonResult
    {
        try {
            $response = $this->client->chat()->create([
                'model' => $this->model,
                'messages' => [
                    ['role' => 'system', 'content' => $request->system],
                    ...$request->messages,
                ],
                'max_tokens' => $request->maxTokens,
                'response_format' => [
                    'type' => 'json_schema',
                    'json_schema' => [
                        'name' => $request->schemaName,
                        'schema' => $request->schema,
                        'strict' => true,
                    ],
                ],
            ]);
        } catch (Throwable $e) {
            throw LanguageModelException::requestFailed($this->provider(), $e);
        }

        $choice = $response->choices[0] ?? null;

        if ($choice === null) {
            throw LanguageModelException::invalidJson($this->provider());
        }

        if ($choice->finishReason === 'length') {
            throw LanguageModelException::truncated($this->provider());
        }

        if ($choice->finishReason === 'content_filter') {
            throw LanguageModelException::refused($this->provider(), 'content_filter');
        }

        try {
            $data = json_decode(self::unfence((string) $choice->message->content), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw LanguageModelException::invalidJson($this->provider(), $e);
        }

        if (! is_array($data)) {
            throw LanguageModelException::invalidJson($this->provider());
        }

        $cached = $response->usage?->promptTokensDetails->cachedTokens ?? 0;

        return new JsonResult(
            data: $data,
            provider: $this->provider(),
            model: $response->model !== '' ? $response->model : $this->model,
            inputTokens: ($response->usage->promptTokens ?? 0) - $cached,
            outputTokens: $response->usage->completionTokens ?? 0,
            cachedInputTokens: $cached,
        );
    }

    /**
     * The JSON inside a ```json … ``` fence, or the text as it is.
     */
    private static function unfence(string $text): string
    {
        $text = trim($text);

        return preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', $text, $match) === 1 ? $match[1] : $text;
    }
}
