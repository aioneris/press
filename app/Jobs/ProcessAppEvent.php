<?php

namespace App\Jobs;

use App\Services\Automations\Runner;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Starts the automations an event concerns. Tried once: the scheduler
 * (app:automations) takes over what a worker could not finish.
 */
class ProcessAppEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public readonly int $eventId) {}

    public function handle(Runner $runner): void
    {
        $runner->process($this->eventId);
    }
}
