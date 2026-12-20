<?php

namespace App\Monitoring\Zinalog;

use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * POSTs events to Zinalog's /api/logs within a short timeout. A failure that
 * would only repeat (bad key, rate limit, server down) pauses sending, so a
 * burst of errors costs one slow request rather than one each.
 *
 * Never throws.
 */
class ZinalogClient
{
    /**
     * This process's own record of pauses, for when the pause store cannot be used.
     *
     * @var array<string, int>
     */
    private array $pausedUntil = [];

    public function configured(): bool
    {
        return config('zinalog.enabled') && filled(config('zinalog.url')) && filled(config('zinalog.api_key'));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{Delivery, ?int} the outcome, and the HTTP status if there was an answer
     */
    public function send(array $payload): array
    {
        if (! $this->configured() || $this->paused()) {
            return [Delivery::Skipped, null];
        }

        $url = (string) config('zinalog.url');
        $apiKey = (string) config('zinalog.api_key');

        for ($try = 0; ; $try++) {
            $response = $this->post($url, $apiKey, $payload);
            $outcome = $this->outcome($response);

            if ($outcome !== Delivery::Unreachable || $try >= (int) config('zinalog.retries')) {
                break;
            }

            usleep(200_000);
        }

        if (in_array($outcome, [Delivery::Unreachable, Delivery::Unauthorised, Delivery::RateLimited], true)) {
            $retryAfter = $outcome === Delivery::RateLimited ? $response?->header('Retry-After') : null;

            $this->pause(is_numeric($retryAfter) ? (int) $retryAfter : (int) config("zinalog.pause_seconds.{$outcome->value}", 60));
        }

        return [$outcome, $response?->status()];
    }

    /**
     * One try with the given details, whatever is saved or paused.
     *
     * @param  array<string, mixed>  $payload
     * @return array{Delivery, ?int, ?string} the outcome, the HTTP status, and the IP address Zinalog refused
     */
    public function test(string $url, string $apiKey, array $payload): array
    {
        $response = $this->post($url, $apiKey, $payload, 5);

        return [$this->outcome($response), $response?->status(), $this->refusedAddress($response)];
    }

    /**
     * The address Zinalog says the key does not allow: "unknown" when it could
     * not tell, null when the refusal did not come from Zinalog.
     */
    private function refusedAddress(?Response $response): ?string
    {
        if ($response?->status() !== 403) {
            return null;
        }

        $error = $response->json('error');

        if (! is_string($error) || ! preg_match('/^IP address (\S+) is not allowed/', $error, $found)) {
            return null;
        }

        return $found[1] === 'unknown' || filter_var($found[1], FILTER_VALIDATE_IP) ? $found[1] : null;
    }

    private function outcome(?Response $response): Delivery
    {
        return match (true) {
            $response === null, $response->serverError() => Delivery::Unreachable,
            in_array($response->status(), [401, 403], true) => Delivery::Unauthorised,
            $response->status() === 429 => Delivery::RateLimited,
            // Any other website may answer 200 too.
            $response->successful() && $response->json('status') === 'logged' => Delivery::Logged,
            default => Delivery::Rejected,
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function post(string $url, string $apiKey, array $payload, ?float $timeout = null): ?Response
    {
        $timeout ??= (float) config('zinalog.timeout');

        try {
            return Http::withToken($apiKey)
                ->acceptJson()
                ->asJson()
                // A followed redirect turns the POST into a GET and loses the event.
                ->withoutRedirecting()
                ->timeout($timeout)
                ->connectTimeout(min(1.0, $timeout))
                ->post($url.'/api/logs', $payload);
        } catch (Throwable) {
            return null;
        }
    }

    private function paused(): bool
    {
        $key = $this->pauseKey();

        try {
            $until = $this->pausedUntil[$key] ?? $this->store()->get($key);
        } catch (Throwable) {
            return false;
        }

        return is_numeric($until) && (int) $until > now()->getTimestamp();
    }

    private function pause(int $seconds): void
    {
        $seconds = max(1, min($seconds, 3600));
        $key = $this->pauseKey();
        $this->pausedUntil[$key] = now()->getTimestamp() + $seconds;

        try {
            $this->store()->put($key, $this->pausedUntil[$key], $seconds);
        } catch (Throwable) {
            // Remembered by this process only.
        }
    }

    /** Tied to the address and key, so correcting either one ends the pause. */
    private function pauseKey(): string
    {
        return 'zinalog:paused:'.hash('sha256', config('zinalog.url').'|'.config('zinalog.api_key'));
    }

    private function store(): Repository
    {
        return Cache::store(config('zinalog.pause_store'));
    }
}
