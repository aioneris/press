<?php

namespace App\Jobs\Newsletter;

use App\Models\NewsletterDelivery;
use App\Models\NewsletterIssue;
use App\Services\Newsletter\Newsletters;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Sends up to Newsletters::BATCH newsletter emails that still wait. When the
 * mail service refuses one, the batch is tried again later from there;
 * only the last try marks the rest as failed. What was sent stays sent.
 */
class SendNewsletterBatch implements ShouldQueue
{
    use Queueable;

    private const LIMIT_KEY = 'newsletter-emails';

    /** Minutes to wait before each new try. */
    private const BACKOFF = [1, 5, 15];

    /** Tries that end because the minute's emails were used up, which are no failure. */
    public int $tries = 50;

    /**
     * @param  list<int>  $deliveryIds
     */
    public function __construct(public readonly int $issueId, public readonly array $deliveryIds) {}

    public function handle(Newsletters $newsletters): void
    {
        $issue = NewsletterIssue::query()->find($this->issueId);

        if ($issue === null || $issue->status !== NewsletterIssue::SENDING) {
            return;
        }

        $deliveries = NewsletterDelivery::query()->with('subscriber')->whereIn('id', $this->deliveryIds)
            ->where('status', NewsletterDelivery::QUEUED)->orderBy('id')->get();

        foreach ($deliveries as $delivery) {
            $delivery->setRelation('issue', $issue);

            if (RateLimiter::tooManyAttempts(self::LIMIT_KEY, max(1, (int) config('newsletter.per_minute')))) {
                $this->release(RateLimiter::availableIn(self::LIMIT_KEY) + 1);
                $newsletters->finishIfDone($issue);

                return;
            }

            RateLimiter::hit(self::LIMIT_KEY, 60);

            try {
                $newsletters->deliver($delivery);
            } catch (Throwable $e) {
                // Kept across tries of this batch.
                $key = "newsletter-batch-failures:{$this->issueId}:".($this->deliveryIds[0] ?? 0);
                cache()->add($key, 0, now()->addDay());
                $failures = (int) cache()->increment($key);

                if ($failures < count(self::BACKOFF) + 1) {
                    $this->release(self::BACKOFF[$failures - 1] * 60);
                    $newsletters->finishIfDone($issue);

                    return;
                }

                $newsletters->failed($delivery, $e->getMessage());
            }
        }

        $newsletters->finishIfDone($issue);
    }
}
