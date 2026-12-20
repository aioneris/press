<?php

namespace Aioneris\PressAi\LanguageModels;

use Anthropic\Core\Exceptions\AuthenticationException;
use OpenAI\Exceptions\ErrorException;
use RuntimeException;
use Throwable;

/**
 * Why a language model request gave no usable answer. Messages are safe to
 * show to administrators: they never contain keys or prompt text.
 */
final class LanguageModelException extends RuntimeException
{
    public const NOT_CONFIGURED = 'not_configured';

    public const REQUEST_FAILED = 'request_failed';

    public const REFUSED = 'refused';

    public const TRUNCATED = 'truncated';

    public const INVALID_JSON = 'invalid_json';

    public function __construct(
        public readonly string $reason,
        public readonly string $provider,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public static function notConfigured(string $provider, string $setting): self
    {
        return new self(self::NOT_CONFIGURED, $provider, "The {$provider} provider is not set up: set {$setting}.");
    }

    public static function unknownProvider(string $provider): self
    {
        return new self(self::NOT_CONFIGURED, $provider, "Unknown AI provider [{$provider}]. Use \"anthropic\", \"openai\" or \"compatible\".");
    }

    public static function requestFailed(string $provider, Throwable $previous): self
    {
        $keyRefused = $previous instanceof AuthenticationException
            || ($previous instanceof ErrorException && $previous->getStatusCode() === 401);

        return new self(self::REQUEST_FAILED, $provider, $keyRefused
            ? "The {$provider} provider did not accept the key."
            : "The {$provider} request failed: ".class_basename($previous).'.', $previous);
    }

    public static function refused(string $provider, ?string $detail = null): self
    {
        return new self(self::REFUSED, $provider, "The {$provider} model declined the request".($detail ? " ({$detail})." : '.'));
    }

    public static function truncated(string $provider): self
    {
        return new self(self::TRUNCATED, $provider, "The {$provider} answer was cut off before it was complete.");
    }

    public static function invalidJson(string $provider, ?Throwable $previous = null): self
    {
        return new self(self::INVALID_JSON, $provider, "The {$provider} answer was not the JSON that was asked for.", $previous);
    }
}
