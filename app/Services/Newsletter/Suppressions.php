<?php

namespace App\Services\Newsletter;

use App\Models\NewsletterSubscriber;
use App\Models\NewsletterSuppression;
use App\Models\Setting;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;

/**
 * Addresses newsletters stop going to. The mail service tells the website
 * through a webhook (Resend, Postmark or Mailgun) when an address bounced
 * for good or its owner marked an email as spam. A bounce that may pass,
 * such as a full mailbox, changes nothing.
 */
class Suppressions
{
    /** Setting key: the secret in the webhook address, which the mail service is given. */
    public const TOKEN = 'newsletter.webhook_token';

    public const PROVIDERS = ['resend' => 'Resend', 'postmark' => 'Postmark', 'mailgun' => 'Mailgun'];

    public function __construct(private readonly NewsletterSubscriptions $subscriptions) {}

    public function suppressed(string $email): bool
    {
        return NewsletterSuppression::query()->where('email', Str::lower(trim($email)))->exists();
    }

    /**
     * Stop newsletters to an address. A complaint also unsubscribes it.
     */
    public function suppress(string $email, string $reason, ?string $provider = null, ?string $detail = null): void
    {
        $email = Str::lower(trim($email));

        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return;
        }

        $suppression = NewsletterSuppression::query()->firstOrNew(['email' => $email]);
        // A complaint outweighs a bounce.
        $suppression->fill([
            'reason' => $suppression->reason === NewsletterSuppression::COMPLAINT ? NewsletterSuppression::COMPLAINT : $reason,
            'provider' => $provider,
            'detail' => $detail === null ? null : Str::limit($detail, 490),
        ])->save();

        if ($reason === NewsletterSuppression::COMPLAINT && ($subscriber = NewsletterSubscriber::query()->where('email', $email)->first()) !== null) {
            $this->subscriptions->unsubscribe($subscriber);
        }
    }

    /** Send newsletters to it again, when staff know it works now. */
    public function lift(string $email): void
    {
        NewsletterSuppression::query()->where('email', Str::lower(trim($email)))->delete();
    }

    /**
     * What a mail service's webhook reports, as suppressions. Unknown events
     * are ignored, so the service can send every kind it has.
     *
     * @param  array<string, mixed>  $payload
     * @return int How many addresses were suppressed
     */
    public function fromWebhook(string $provider, array $payload): int
    {
        $found = match ($provider) {
            'resend' => $this->resend($payload),
            'postmark' => $this->postmark($payload),
            'mailgun' => $this->mailgun($payload),
            default => [],
        };

        foreach ($found as [$email, $reason, $detail]) {
            $this->suppress($email, $reason, $provider, $detail);
        }

        return count($found);
    }

    /** The secret part of the webhook address, made the first time it is asked for. */
    public function token(): string
    {
        $token = (string) Setting::getValue(self::TOKEN, '');

        if ($token === '') {
            $token = Str::random(40);
            Setting::query()->updateOrCreate(['key' => self::TOKEN], ['value' => $token, 'type' => 'string', 'group' => 'email']);
            Setting::forgetCache();
        }

        return $token;
    }

    public function webhookUrl(string $provider): string
    {
        return route('webhooks.mail', ['provider' => $provider, 'token' => $this->token()]);
    }

    public function validToken(string $token): bool
    {
        $known = (string) Setting::getValue(self::TOKEN, '');

        return $known !== '' && hash_equals($known, $token);
    }

    /**
     * email.bounced (only "Permanent") and email.complained.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{string, string, string|null}>
     */
    private function resend(array $payload): array
    {
        $type = $payload['type'] ?? null;
        $data = (array) ($payload['data'] ?? []);
        $reason = match (true) {
            $type === 'email.complained' => NewsletterSuppression::COMPLAINT,
            $type === 'email.bounced' && in_array(Arr::get($data, 'bounce.type', 'Permanent'), ['Permanent', 'permanent'], true) => NewsletterSuppression::BOUNCE,
            default => null,
        };

        if ($reason === null) {
            return [];
        }

        $detail = is_string($message = Arr::get($data, 'bounce.message')) ? $message : null;

        return array_values(array_map(fn (string $email) => [$email, $reason, $detail], array_filter((array) ($data['to'] ?? []), 'is_string')));
    }

    /**
     * Bounce (HardBounce, BadEmailAddress, ManuallyDeactivated) and SpamComplaint.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{string, string, string|null}>
     */
    private function postmark(array $payload): array
    {
        $email = $payload['Email'] ?? $payload['Recipient'] ?? null;
        $reason = match (true) {
            ($payload['RecordType'] ?? null) === 'SpamComplaint' => NewsletterSuppression::COMPLAINT,
            ($payload['RecordType'] ?? null) === 'Bounce' && in_array($payload['Type'] ?? null, ['HardBounce', 'BadEmailAddress', 'ManuallyDeactivated', 'SpamNotification'], true) => NewsletterSuppression::BOUNCE,
            default => null,
        };

        return $reason === null || ! is_string($email) ? [] : [[$email, $reason, is_string($payload['Description'] ?? null) ? $payload['Description'] : null]];
    }

    /**
     * failed with severity "permanent", and complained.
     *
     * @param  array<string, mixed>  $payload
     * @return list<array{string, string, string|null}>
     */
    private function mailgun(array $payload): array
    {
        $event = (array) ($payload['event-data'] ?? []);
        $email = $event['recipient'] ?? null;
        $reason = match (true) {
            ($event['event'] ?? null) === 'complained' => NewsletterSuppression::COMPLAINT,
            ($event['event'] ?? null) === 'failed' && ($event['severity'] ?? null) === 'permanent' => NewsletterSuppression::BOUNCE,
            default => null,
        };
        $detail = Arr::get($event, 'delivery-status.description') ?: Arr::get($event, 'delivery-status.message');

        return $reason === null || ! is_string($email) ? [] : [[$email, $reason, is_string($detail) ? $detail : null]];
    }
}
