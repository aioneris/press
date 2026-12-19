<?php

namespace App\Services\Automations;

use App\Jobs\ProcessAppEvent;
use App\Models\AppEvent;
use App\Models\AppRecord;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\Entry;
use App\Support\Features;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Writes down what happens in collections, in the same transaction as the
 * change, and hands it to the queue once that is saved. What the queue
 * misses is picked up by the scheduler (app:automations).
 *
 * One instance per request or job: it knows which run is at work, so what
 * an automation sets off is counted as part of the same chain.
 */
class Outbox
{
    private int $quiet = 0;

    /** @var list<AutomationRun> */
    private array $runs = [];

    /**
     * Call inside the transaction that makes the change.
     *
     * @param  array<string, mixed>  $details
     */
    public function record(string $type, AppRecord|Entry $item, array $details = []): void
    {
        if ($this->quiet > 0 || ! Features::apps()) {
            return;
        }

        $cause = $this->run();
        $wanted = Automation::query()->enabled()->where('collection_id', $item->collection_id)->where('trigger', $type)->exists();

        // What an automation made is always noted, so dates on it later still belong to the chain (DateTriggers).
        if (! $wanted && ! ($cause !== null && $type === Definition::CREATED)) {
            return;
        }

        $event = AppEvent::query()->create([
            'type' => $type,
            'collection_id' => $item->collection_id,
            'subject_type' => $item->getMorphClass(),
            'subject_id' => $item->getKey(),
            'details' => $details === [] ? null : $details,
            'depth' => $cause === null ? 0 : $cause->event->depth + 1,
            'root_id' => $cause?->root_id,
        ]);

        self::queue($event->getKey());
    }

    public static function queue(int $eventId): void
    {
        DB::afterCommit(function () use ($eventId): void {
            try {
                ProcessAppEvent::dispatch($eventId);
            } catch (Throwable $e) {
                // The change itself is saved; the scheduler takes the event from here.
                report($e);
            }
        });
    }

    /**
     * Make changes nothing reacts to, such as an import.
     *
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    public function quietly(callable $change): mixed
    {
        $this->quiet++;

        try {
            return $change();
        } finally {
            $this->quiet--;
        }
    }

    /**
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    public function during(AutomationRun $run, callable $change): mixed
    {
        $this->runs[] = $run;

        try {
            return $change();
        } finally {
            array_pop($this->runs);
        }
    }

    /**
     * The run making changes now, if any.
     */
    public function run(): ?AutomationRun
    {
        return $this->runs === [] ? null : $this->runs[array_key_last($this->runs)];
    }
}
