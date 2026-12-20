<?php

namespace App\Services\Billing\Paystack;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Thin wrapper over the Paystack REST API (https://paystack.com/docs/api).
 * Amounts are in the currency's smallest unit (kobo, pesewas, cents).
 */
class PaystackClient
{
    /**
     * @param  array<string, mixed>  $plan  name, amount, interval, currency
     * @return array<string, mixed>
     */
    public function createPlan(array $plan): array
    {
        return $this->send('post', '/plan', $plan);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function initializeTransaction(array $payload): array
    {
        return $this->send('post', '/transaction/initialize', $payload);
    }

    /**
     * @return array<string, mixed>
     */
    public function verifyTransaction(string $reference): array
    {
        return $this->send('get', '/transaction/verify/'.rawurlencode($reference));
    }

    /**
     * Subscriptions of one customer on one plan, newest first.
     *
     * @return list<array<string, mixed>>
     */
    public function subscriptions(int|string $customerId, int|string $planId): array
    {
        /** @var list<array<string, mixed>> */
        return $this->send('get', '/subscription', ['customer' => $customerId, 'plan' => $planId, 'perPage' => 10]);
    }

    /**
     * @return array<string, mixed>
     */
    public function subscription(string $code): array
    {
        return $this->send('get', '/subscription/'.rawurlencode($code));
    }

    public function disableSubscription(string $code, string $emailToken): void
    {
        $this->send('post', '/subscription/disable', ['code' => $code, 'token' => $emailToken]);
    }

    public function enableSubscription(string $code, string $emailToken): void
    {
        $this->send('post', '/subscription/enable', ['code' => $code, 'token' => $emailToken]);
    }

    /**
     * Paystack signs webhook bodies with HMAC-SHA512 of the secret key.
     */
    public function validSignature(string $payload, ?string $signature): bool
    {
        $secret = (string) config('services.paystack.secret');

        return $secret !== '' && is_string($signature) && hash_equals(hash_hmac('sha512', $payload, $secret), $signature);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function send(string $method, string $path, array $data = []): array
    {
        $response = $this->http()->{$method}($path, $data);
        $body = $response->json();

        if (! $response->successful() || ! is_array($body) || ($body['status'] ?? false) !== true) {
            $message = is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : 'HTTP '.$response->status();

            throw new RuntimeException("Paystack request failed ({$path}): {$message}", $response->status());
        }

        return is_array($body['data'] ?? null) ? $body['data'] : [];
    }

    private function http(): PendingRequest
    {
        $secret = (string) config('services.paystack.secret');

        if ($secret === '') {
            throw new RuntimeException('Paystack is not configured.');
        }

        return Http::baseUrl((string) config('services.paystack.base_url', 'https://api.paystack.co'))
            ->withToken($secret)
            ->acceptJson()
            ->asJson()
            ->timeout(20)
            ->retry(2, 250, throw: false);
    }
}
