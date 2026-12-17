<?php

namespace Aioneris\PressAi\LanguageModels;

/**
 * A language model provider (Anthropic or OpenAI) behind one interface, so
 * the site builder never depends on a provider's SDK.
 */
interface LanguageModel
{
    /**
     * Ask for one JSON object matching the request's schema.
     *
     * @throws LanguageModelException When the provider fails, declines, or the answer is unusable.
     */
    public function generateJson(JsonRequest $request): JsonResult;

    /** "anthropic" or "openai". */
    public function provider(): string;

    public function model(): string;
}
