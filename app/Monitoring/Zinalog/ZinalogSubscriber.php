<?php

namespace App\Monitoring\Zinalog;

use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\Looping;

/**
 * Tells Zinalog which job a queue worker is on. The worker reports a job's
 * exception after its last job event, so a failed job is only forgotten on
 * the next loop. Jobs on the sync connection belong to whatever ran them.
 */
final class ZinalogSubscriber
{
    public function __construct(private readonly Zinalog $zinalog) {}

    public function subscribe(Dispatcher $events): void
    {
        $events->listen(JobProcessing::class, function (JobProcessing $event): void {
            if ($event->connectionName === 'sync') {
                return;
            }

            // A worker outlives a save in Site Settings.
            ZinalogSettings::apply();

            $this->zinalog->setJob([
                'name' => $event->job->resolveName(),
                'queue' => $event->job->getQueue(),
                'attempt' => $event->job->attempts(),
            ]);
        });

        $events->listen(JobProcessed::class, function (JobProcessed $event): void {
            if ($event->connectionName !== 'sync') {
                $this->zinalog->setJob(null);
            }
        });

        $events->listen(Looping::class, fn () => $this->zinalog->setJob(null));
    }
}
