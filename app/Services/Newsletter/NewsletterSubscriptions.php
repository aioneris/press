<?php

namespace App\Services\Newsletter;

use App\Events\Newsletter\NewsletterSubscribed;
use App\Events\Newsletter\NewsletterUnsubscribed;
use App\Models\Form;
use App\Models\NewsletterSubscriber;
use App\Models\NewsletterSuppression;
use App\Models\Setting;
use App\Notifications\ConfirmNewsletterSubscription;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Throwable;

/**
 * Newsletter sign-ups. With double opt-in (the default) a new address gets
 * a confirmation email and only counts as subscribed once the link is
 * clicked. One record per address, so signing up twice changes nothing.
 * Newsletters go out with Newsletters; the Newsletter events let other
 * services follow the list too.
 */
class NewsletterSubscriptions
{
    public const DOUBLE_OPT_IN = 'newsletter.double_opt_in';

    /** Minutes before another confirmation email may go to the same address. */
    private const RESEND_MINUTES = 10;

    public function doubleOptIn(): bool
    {
        return Setting::getBooleanValue(self::DOUBLE_OPT_IN, true);
    }

    public function subscribe(string $email, ?string $name, ?Form $form, ?string $consentText): NewsletterSubscriber
    {
        $email = Str::lower(trim($email));

        $subscriber = NewsletterSubscriber::query()->firstOrNew(['email' => $email]);

        if ($subscriber->exists && $subscriber->status === NewsletterSubscriber::SUBSCRIBED) {
            return $subscriber;
        }

        $subscriber->fill([
            'name' => filled($name) ? Str::limit(trim($name), 252) : $subscriber->name,
            'form_id' => $form?->getKey() ?? $subscriber->form_id,
            'consent_text' => $consentText,
            'consented_at' => $consentText !== null ? now() : null,
            'unsubscribed_at' => null,
        ]);

        if (! $this->doubleOptIn()) {
            $subscriber->fill(['status' => NewsletterSubscriber::SUBSCRIBED, 'confirmed_at' => now()])->save();
            NewsletterSubscribed::dispatch($subscriber);

            return $subscriber;
        }

        $recentlySent = $subscriber->confirmation_sent_at?->gt(now()->subMinutes(self::RESEND_MINUTES)) ?? false;
        $subscriber->status = NewsletterSubscriber::PENDING;
        $subscriber->save();

        if (! $recentlySent) {
            $this->sendConfirmation($subscriber);
        }

        return $subscriber;
    }

    public function confirm(NewsletterSubscriber $subscriber): void
    {
        if ($subscriber->status === NewsletterSubscriber::SUBSCRIBED) {
            return;
        }

        $subscriber->forceFill(['status' => NewsletterSubscriber::SUBSCRIBED, 'confirmed_at' => now(), 'unsubscribed_at' => null])->save();
        // The confirmation email arrived and was clicked: the address works, and its owner wants newsletters again.
        NewsletterSuppression::query()->where('email', $subscriber->email)->delete();
        NewsletterSubscribed::dispatch($subscriber);
    }

    public function unsubscribe(NewsletterSubscriber $subscriber): void
    {
        if ($subscriber->status === NewsletterSubscriber::UNSUBSCRIBED) {
            return;
        }

        $wasSubscribed = $subscriber->status === NewsletterSubscriber::SUBSCRIBED;
        $subscriber->forceFill(['status' => NewsletterSubscriber::UNSUBSCRIBED, 'unsubscribed_at' => now()])->save();

        if ($wasSubscribed) {
            NewsletterUnsubscribed::dispatch($subscriber);
        }
    }

    private function sendConfirmation(NewsletterSubscriber $subscriber): void
    {
        try {
            Notification::route('mail', $subscriber->email)->notify(new ConfirmNewsletterSubscription($subscriber));
            $subscriber->forceFill(['confirmation_sent_at' => now()])->save();
        } catch (Throwable $e) {
            Log::error('A newsletter confirmation email could not be sent.', ['subscriber' => $subscriber->getKey(), 'error' => $e->getMessage()]);
        }
    }
}
