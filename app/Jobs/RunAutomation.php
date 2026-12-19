<?php

namespace App\Jobs;

use App\Services\Automations\Runner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Carries out one run. Tried once: retries are the run's own (Runner).
 */
class RunAutomation implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public function __construct(public readonly int $runId) {}

    public function handle(Runner $runner): void
    {
        $runner->run($this->runId);
    }
}
