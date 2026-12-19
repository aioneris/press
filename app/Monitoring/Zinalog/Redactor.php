<?php

namespace App\Monitoring\Zinalog;

use BackedEnum;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Model;
use JsonSerializable;
use Stringable;
use Throwable;
use UnitEnum;

/**
 * Everything sent to Zinalog passes through here first: messages, stack
 * traces and metadata. Secrets and personal details are replaced, whatever
 * they are found in, and values are reduced to plain JSON.
 *
 * Errors are read in another system: when in doubt, leave it out.
 */
final class Redactor
{
    public const string REDACTED = '[redacted]';

    /** Keys whose values are never sent, matched as whole words of the key (api_key, X-Auth-Token, user_password). */
    private const array SENSITIVE_WORDS = [
        'password', 'passwd', 'secret', 'token', 'authorization', 'auth', 'cookie', 'cookies', 'session',
        'apikey', 'api', 'key', 'signature', 'credential', 'credentials', 'otp', 'pin', 'cvv', 'cvc',
        'card', 'iban', 'recovery', 'email', 'phone', 'address', 'ip', 'birth',
    ];

    /** Whole-key names that are fine even though they contain a sensitive word. */
    private const array ALLOWED_KEYS = ['cache_key', 'setting_key'];

    private const int MAX_DEPTH = 5;

    private const int MAX_ITEMS = 50;

    /**
     * @var array<string, string> pattern => replacement, applied in order
     */
    private const array PATTERNS = [
        // Credentials in URLs, then the queries of signed URLs.
        '#(?<=://)[^/\s:@]+:[^/\s@]+@#' => '[redacted]@',
        '#(https?://[^\s?"\'<>]+)\?[^\s"\'<>]*(?:X-Amz-|signature=|Signature=|token=|expires=)[^\s"\'<>]*#' => '$1?[redacted]',
        // Bearer and Basic headers, provider keys, JWTs.
        '/\b(Bearer|Basic)\s+[A-Za-z0-9._~+\/=-]{12,}/i' => '$1 [redacted]',
        '/\b(?:(?:sk|pk|rk)_(?:live|test)|whsec|re|gh[opsu]|github_pat)_[A-Za-z0-9_]{12,}/' => '[redacted-key]',
        '/\bsk-[A-Za-z0-9_-]{16,}/' => '[redacted-key]',
        '/\beyJ[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+/' => '[redacted-jwt]',
        // key=value and "key": "value" pairs with a sensitive key.
        '/\b([A-Za-z_-]*(?:password|secret|token|api_key|apikey|authorization|cookie)[A-Za-z_-]*)(\s*[=:]\s*)("[^"]*"|\'[^\']*\'|[^\s,;&"\'}]+)/i' => '$1$2[redacted]',
        // Database "Key (email)=(ada@example.com)" details: the column is useful, the value is not.
        '/\(([^()]*)\)=\(([^()]*)\)/' => '($1)=([redacted])',
        // Personal details.
        '/[A-Za-z0-9._%+-]+@[A-Za-z0-9.-]+\.[A-Za-z]{2,}/' => '[email]',
        '/(?<![\w.])(?:\+?234|0)[789][01]\d{8}(?![\w.])/' => '[phone]',
        '/(?<![\w.])\+[1-9]\d{7,14}(?![\w.])/' => '[phone]',
    ];

    public function string(?string $text): string
    {
        // Broken UTF-8 could not be sent as JSON.
        $text = mb_scrub((string) $text, 'UTF-8');

        if ($text === '') {
            return '';
        }

        $text = preg_replace(array_keys(self::PATTERNS), array_values(self::PATTERNS), $text) ?? self::REDACTED;

        // Card numbers: 13 to 19 digits, spaced or not, that pass the Luhn check.
        return (string) preg_replace_callback(
            '/(?<!\d)(?:\d[ -]?){12,18}\d(?!\d)/',
            fn (array $match) => self::luhn((string) preg_replace('/\D/', '', $match[0])) ? '[card]' : $match[0],
            $text,
        );
    }

    /**
     * Plain JSON values with every sensitive key and string redacted.
     *
     * @param  array<array-key, mixed>  $values
     * @return array<array-key, mixed>
     */
    public function array(array $values, int $depth = 0): array
    {
        $clean = [];
        $count = 0;

        foreach ($values as $key => $value) {
            if (++$count > self::MAX_ITEMS) {
                $clean['…'] = (count($values) - self::MAX_ITEMS).' more';

                break;
            }

            $clean[$key] = is_string($key) && $this->isSensitiveKey($key)
                ? self::REDACTED
                : $this->value($value, $depth + 1);
        }

        return $clean;
    }

    public function isSensitiveKey(string $key): bool
    {
        $normalised = strtolower((string) preg_replace('/(?<=[a-z0-9])(?=[A-Z])/', '_', $key));

        if (in_array($normalised, self::ALLOWED_KEYS, true)) {
            return false;
        }

        $words = preg_split('/[^a-z0-9]+/', $normalised, flags: PREG_SPLIT_NO_EMPTY) ?: [];

        return array_intersect($words, self::SENSITIVE_WORDS) !== [];
    }

    private function value(mixed $value, int $depth): mixed
    {
        return match (true) {
            $value === null, is_bool($value), is_int($value), is_float($value) => $value,
            is_string($value) => $this->string($value),
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof DateTimeInterface => $value->format(DATE_ATOM),
            // A model is named by its class and key, never its attributes.
            $value instanceof Model => class_basename($value).'#'.$value->getKey(),
            $value instanceof Throwable => $value::class.': '.$this->string($value->getMessage()),
            $depth >= self::MAX_DEPTH => is_object($value) ? $value::class : '[array]',
            is_array($value) => $this->array($value, $depth),
            $value instanceof JsonSerializable => $this->value($value->jsonSerialize(), $depth),
            $value instanceof Stringable => $this->string((string) $value),
            is_object($value) => $value::class,
            default => get_debug_type($value),
        };
    }

    private static function luhn(string $digits): bool
    {
        $sum = 0;

        foreach (array_reverse(str_split($digits)) as $i => $digit) {
            $digit = (int) $digit * ($i % 2 === 1 ? 2 : 1);
            $sum += $digit > 9 ? $digit - 9 : $digit;
        }

        return $sum % 10 === 0;
    }
}
