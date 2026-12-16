<?php

namespace Chikaima\PressAi\LanguageModels;

/**
 * One request for a JSON answer.
 *
 * The schema must suit strict structured output on both providers: every
 * object sets "additionalProperties": false and lists all of its properties
 * as required (make a value optional with a null type instead).
 */
final readonly class JsonRequest
{
    /**
     * @param  string  $system  Instructions that stay the same between requests (cached where the provider supports it).
     * @param  list<array{role: 'user'|'assistant', content: string}>  $messages
     * @param  string  $schemaName  Short identifier for the schema, letters, digits, "_" and "-" only.
     * @param  array<string, mixed>  $schema  JSON Schema for the answer.
     */
    public function __construct(
        public string $system,
        public array $messages,
        public string $schemaName,
        public array $schema,
        public int $maxTokens = 16000,
    ) {}
}
