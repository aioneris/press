<?php

namespace Chikaima\PressAi\LanguageModels;

/**
 * A JSON answer and what it cost in tokens (recorded with each build).
 */
final readonly class JsonResult
{
    /**
     * @param  array<string, mixed>  $data
     * @param  string  $model  The model that answered (may differ from the requested one after a fallback).
     * @param  int  $inputTokens  Input tokens billed at the full rate.
     * @param  int  $cachedInputTokens  Input tokens read from the provider's prompt cache.
     */
    public function __construct(
        public array $data,
        public string $provider,
        public string $model,
        public int $inputTokens,
        public int $outputTokens,
        public int $cachedInputTokens = 0,
    ) {}
}
