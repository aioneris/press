<?php

namespace App\Monitoring\Zinalog;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Monolog\Level;
use Monolog\LogRecord;
use Throwable;

/**
 * Forwards log records, and so reported exceptions and failed jobs, to
 * Zinalog.
 *
 * In a web request events wait until the response has gone, so visitors
 * never wait on Zinalog; in the console and queue workers they go at once.
 * Its own failures are written to the local log only.
 */
class Zinalog
{
    /** Route parameters that open something: left out of the address sent. */
    private const SECRET_PARAMETERS = ['token', 'code', 'hash', 'email', 'key', 'signature', 'secret'];

    /** Set while sending, so a record logged on the way is not sent in turn. */
    private bool $sending = false;

    /**
     * Events waiting for the end of the web request.
     *
     * @var array<string, array{payload: array<string, mixed>, repeats: int}>
     */
    private array $buffer = [];

    private int $dropped = 0;

    private bool $flushRegistered = false;

    /**
     * The job a queue worker is running.
     *
     * @var array<string, mixed>|null
     */
    private ?array $job = null;

    /**
     * Failures already noted locally, so each kind is logged once per process.
     *
     * @var array<string, true>
     */
    private array $noted = [];

    public function __construct(
        private readonly Application $app,
        private readonly ZinalogClient $client,
        private readonly ZinalogPayload $payloads,
    ) {}

    public function capture(LogRecord $record): void
    {
        if ($this->sending
            || ! $this->client->configured()
            || $record->level->isLowerThan(Level::fromName((string) config('zinalog.level')))) {
            return;
        }

        $payload = $this->payloads->fromRecord($record, $this->metadata(), (string) config('zinalog.service'));

        $this->app->runningInConsole() ? $this->deliver($payload) : $this->hold($payload);
    }

    /**
     * Keep an event until the request ends.
     *
     * @param  array<string, mixed>  $payload
     */
    public function hold(array $payload): void
    {
        $same = md5($payload['level'].'|'.($payload['metadata']['exception_class'] ?? '').'|'.$payload['message']);

        if (isset($this->buffer[$same])) {
            $this->buffer[$same]['repeats']++;
        } elseif (count($this->buffer) >= (int) config('zinalog.buffer_limit')) {
            $this->dropped++;
        } else {
            $this->buffer[$same] = ['payload' => $payload, 'repeats' => 0];
        }

        if (! $this->flushRegistered) {
            $this->flushRegistered = true;
            $this->app->terminating(fn () => $this->flush());
            // A fatal error (out of memory, time limit) never reaches terminating().
            register_shutdown_function(fn () => $this->flush());
        }
    }

    /**
     * Send what the request held back. Safe to call more than once.
     */
    public function flush(): void
    {
        [$buffer, $dropped] = [$this->buffer, $this->dropped];
        [$this->buffer, $this->dropped] = [[], 0];

        foreach ($buffer as $event) {
            $event['payload']['metadata'] += array_filter(['repeats' => $event['repeats'], 'events_dropped' => $dropped]);
            $dropped = 0;

            $this->deliver($event['payload']);
        }
    }

    /**
     * Send a made-up error with the given details, saved or not.
     *
     * @return array{Delivery, ?int, ?string}
     */
    public function test(string $url, string $apiKey, string $service): array
    {
        $this->sending = true;

        try {
            return $this->client->test(ZinalogSettings::baseUrl($url), trim($apiKey), [
                'message' => 'Test error from Press by C (safe to ignore)',
                'level' => 'error',
                'service' => ZinalogPayload::cut(ZinalogSettings::service($service), ZinalogPayload::SERVICE_BYTES),
                'metadata' => ['environment' => $this->app->environment(), 'test' => true],
                'fingerprint' => 'press:zinalog-test',
            ]);
        } finally {
            $this->sending = false;
        }
    }

    /**
     * @param  array<string, mixed>|null  $job
     */
    public function setJob(?array $job): void
    {
        $this->job = $job;
    }

    /**
     * Where the event came from, using only what is already loaded.
     *
     * @return array<string, mixed>
     */
    private function metadata(): array
    {
        $metadata = ['environment' => $this->app->environment()];

        try {
            $request = $this->app->bound('request') ? $this->app->make('request') : null;

            $metadata += match (true) {
                $this->job !== null => ['job' => $this->job],
                $request?->route() !== null => [
                    'user_id' => Auth::hasUser() ? Auth::id() : null,
                    'request' => [
                        'method' => $request->method(),
                        'path' => $this->path($request),
                        'route' => $request->route()->getName(),
                    ],
                ],
                $this->app->runningInConsole() => ['command' => $_SERVER['argv'][1] ?? null],
                default => [],
            };
        } catch (Throwable) {
            // Sent without it.
        }

        return array_filter($metadata, fn (mixed $value) => $value !== null);
    }

    /**
     * The address without its query string, and without the tokens some links carry in the path.
     */
    private function path(Request $request): string
    {
        $path = '/'.ltrim($request->path(), '/');

        foreach ($request->route()->originalParameters() as $name => $value) {
            if (is_string($value) && $value !== '' && Str::contains($name, self::SECRET_PARAMETERS, ignoreCase: true)) {
                $path = str_replace([$value, rawurlencode($value)], Redactor::REDACTED, $path);
            }
        }

        return $path;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function deliver(array $payload): void
    {
        $this->sending = true;

        try {
            [$outcome, $status] = $this->client->send($payload);

            if (! in_array($outcome, [Delivery::Logged, Delivery::Skipped], true) && ! isset($this->noted[$outcome->value])) {
                $this->noted[$outcome->value] = true;

                Log::warning('Zinalog did not log an event.', ['reason' => $outcome->value, 'status' => $status, 'url' => config('zinalog.url')]);
            }
        } catch (Throwable) {
            // Reporting an error must never cause one.
        } finally {
            $this->sending = false;
        }
    }
}
