<?php

namespace App\Monitoring\Zinalog;

use Illuminate\Database\QueryException;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

/**
 * Turns a log record into the JSON Zinalog's /api/logs takes (message,
 * level, service, stack, metadata, fingerprint), redacted and cut to
 * Zinalog's limits so an oversized event is never refused over and over.
 */
final class ZinalogPayload
{
    public const int MESSAGE_BYTES = 32_000;

    public const int STACK_BYTES = 64_000;

    public const int METADATA_BYTES = 64_000;

    public const int SERVICE_BYTES = 200;

    public const int FINGERPRINT_CHARACTERS = 200;

    /** Exceptions in a chain (getPrevious()) included in the stack. */
    private const int CHAIN = 3;

    private const int FRAMES = 60;

    public function __construct(private Redactor $redactor) {}

    /**
     * Zinalog knows debug, info, warning and error: notice is info, and
     * everything above error is error.
     */
    public static function level(Level $level): string
    {
        return match (true) {
            $level === Level::Debug => 'debug',
            $level === Level::Info, $level === Level::Notice => 'info',
            $level === Level::Warning => 'warning',
            default => 'error',
        };
    }

    /**
     * @param  array<string, mixed>  $metadata  This app's own fields (environment, ids, request): already safe.
     * @return array{message: string, level: string, service: string, stack?: string, metadata: array<string, mixed>, fingerprint?: string}
     */
    public function fromRecord(LogRecord $record, array $metadata, string $service): array
    {
        $context = $record->context;
        $exception = ($context['exception'] ?? null) instanceof Throwable ? $context['exception'] : null;
        $fingerprint = is_string($context['fingerprint'] ?? null) ? $context['fingerprint'] : null;
        unset($context['exception'], $context['fingerprint']);

        $metadata += array_filter([
            'exception_class' => $exception ? $exception::class : null,
            'laravel_level' => strtolower($record->level->getName()),
        ]);

        $logContext = $this->redactor->array($context + $record->extra);

        if ($logContext !== []) {
            $metadata['context'] = $logContext;
        }

        $message = $exception instanceof QueryException ? $this->queryMessage($exception) : $record->message;

        if (trim($message) === '') {
            $message = $exception ? $exception::class : 'Log entry without a message';
        }

        $payload = [
            'message' => self::cut($this->redactor->string($message), self::MESSAGE_BYTES),
            'level' => self::level($record->level),
            'service' => self::cut($service, self::SERVICE_BYTES),
            'metadata' => self::fitMetadata($metadata),
        ];

        if ($exception !== null) {
            $payload['stack'] = self::cut($this->stack($exception), self::STACK_BYTES);
        }

        if ($fingerprint !== null && trim($fingerprint) !== '') {
            $payload['fingerprint'] = mb_substr($this->redactor->string($fingerprint), 0, self::FINGERPRINT_CHARACTERS);
        }

        return $payload;
    }

    /**
     * Cut to at most $bytes of UTF-8 without splitting a character.
     */
    public static function cut(string $text, int $bytes): string
    {
        if (strlen($text) <= $bytes) {
            return $text;
        }

        $marker = '… [truncated]';

        return mb_strcut($text, 0, $bytes - strlen($marker), 'UTF-8').$marker;
    }

    /**
     * Metadata within Zinalog's limit: the log context goes first, then long
     * strings are shortened, rather than the event being refused.
     *
     * @param  array<string, mixed>  $metadata
     * @return array<string, mixed>
     */
    public static function fitMetadata(array $metadata): array
    {
        if (self::bytes($metadata) <= self::METADATA_BYTES) {
            return $metadata;
        }

        if (isset($metadata['context'])) {
            $metadata['context'] = self::shorten($metadata['context'], 500);
        }

        if (self::bytes($metadata) > self::METADATA_BYTES) {
            $metadata['context'] = '[dropped: too large]';
        }

        if (self::bytes($metadata) > self::METADATA_BYTES) {
            $metadata = self::shorten($metadata, 200);
        }

        return $metadata;
    }

    /**
     * The exception, then its causes, one frame a line, without arguments
     * (which hold request data) and with paths inside the app relative to it.
     */
    private function stack(Throwable $exception): string
    {
        $lines = [];

        for ($i = 0; $exception !== null && $i < self::CHAIN; $i++, $exception = $exception->getPrevious()) {
            $lines[] = ($i === 0 ? '' : "\nCaused by: ").$exception::class.': '
                .$this->redactor->string($exception instanceof QueryException ? $this->queryMessage($exception) : $exception->getMessage())
                .' at '.self::path($exception->getFile()).':'.$exception->getLine();

            foreach (array_slice($exception->getTrace(), 0, self::FRAMES) as $n => $frame) {
                $where = isset($frame['file']) ? self::path($frame['file']).'('.($frame['line'] ?? '?').')' : '[internal]';
                $call = ($frame['class'] ?? '').($frame['type'] ?? '').$frame['function'];
                $lines[] = "#{$n} {$where}: {$call}()";
            }
        }

        // Closures are named after the file they are in, so paths turn up in function names too.
        return str_replace(rtrim(base_path(), '/').'/', '', implode("\n", $lines));
    }

    /**
     * A query's message without its bindings: the SQL with placeholders and the driver's own error.
     */
    private function queryMessage(QueryException $exception): string
    {
        $driver = $exception->getPrevious()?->getMessage() ?? $exception->getMessage();

        return $driver.' (SQL: '.$exception->getSql().')';
    }

    private static function path(string $file): string
    {
        $base = rtrim(base_path(), '/').'/';

        return str_starts_with($file, $base) ? substr($file, strlen($base)) : basename($file);
    }

    private static function bytes(mixed $value): int
    {
        return strlen((string) json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    private static function shorten(mixed $value, int $bytes): mixed
    {
        return match (true) {
            is_string($value) => self::cut($value, $bytes),
            is_array($value) => array_map(fn (mixed $item) => self::shorten($item, $bytes), $value),
            default => $value,
        };
    }
}
