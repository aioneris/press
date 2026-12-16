<?php

namespace Chikaima\PressAi\LanguageModels;

use Anthropic\Beta\Messages\BetaTextBlock;
use Anthropic\Client;
use Anthropic\Core\Exceptions\AnthropicException;
use JsonException;

/**
 * Claude through the official Anthropic SDK, with structured JSON output.
 *
 * Server-side refusal fallbacks are on by default: if the model declines
 * for policy reasons, the API retries the same request on Anthropic's
 * default fallback model within the same call.
 */
final class AnthropicLanguageModel implements LanguageModel
{
    private const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    public function __construct(
        private readonly Client $client,
        private readonly string $model,
        private readonly string $effort = 'medium',
        private readonly bool $fallbacks = true,
    ) {}

    public function provider(): string
    {
        return 'anthropic';
    }

    public function model(): string
    {
        return $this->model;
    }

    public function generateJson(JsonRequest $request): JsonResult
    {
        try {
            $message = $this->client->beta->messages->create(
                maxTokens: $request->maxTokens,
                messages: $request->messages,
                model: $this->model,
                fallbacks: $this->fallbacks ? 'default' : null,
                outputConfig: [
                    'effort' => $this->effort,
                    'format' => ['type' => 'json_schema', 'schema' => $request->schema],
                ],
                // The instructions are the same on every request, so they are cached.
                system: [['type' => 'text', 'text' => $request->system, 'cacheControl' => ['type' => 'ephemeral']]],
                betas: $this->fallbacks ? [self::FALLBACK_BETA] : null,
            );
        } catch (AnthropicException $e) {
            throw LanguageModelException::requestFailed($this->provider(), $e);
        }

        if ($message->stopReason === 'refusal') {
            throw LanguageModelException::refused($this->provider(), $message->stopDetails?->category);
        }

        if ($message->stopReason === 'max_tokens') {
            throw LanguageModelException::truncated($this->provider());
        }

        $text = null;
        foreach ($message->content as $block) {
            if ($block instanceof BetaTextBlock) {
                $text = $block->text;
                break;
            }
        }

        try {
            $data = json_decode($text ?? '', true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw LanguageModelException::invalidJson($this->provider(), $e);
        }

        if (! is_array($data)) {
            throw LanguageModelException::invalidJson($this->provider());
        }

        return new JsonResult(
            data: $data,
            provider: $this->provider(),
            model: $message->model,
            inputTokens: $message->usage->inputTokens + ($message->usage->cacheCreationInputTokens ?? 0),
            outputTokens: $message->usage->outputTokens,
            cachedInputTokens: $message->usage->cacheReadInputTokens ?? 0,
        );
    }
}
