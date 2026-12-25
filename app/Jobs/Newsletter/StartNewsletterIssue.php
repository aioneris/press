<?php

namespace App\Jobs\Newsletter;

use App\Models\NewsletterIssue;
use App\Services\Newsletter\Newsletters;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Writes who a newsletter goes to, and queues the batches that send it.
 */
class StartNewsletterIssue implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $issueId) {}

    public function handle(Newsletters $newsletters): void
    {
        $issue = NewsletterIssue::query()->find($this->issueId);

        if ($issue !== null) {
            $newsletters->prepare($issue);
        }
    }
}
