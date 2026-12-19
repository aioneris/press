<?php

namespace App\Jobs;

use App\Models\ContentCollection;
use App\Services\Apps\Records;
use App\Services\Collections\EntryIndex;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * Refreshes what lists and search read for a large collection after its
 * fields or address changed. Remembers the last entry done, so a retry
 * carries on instead of starting again.
 */
class RebuildCollectionIndex implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $backoff = 30;

    private string $progress;

    public function __construct(public readonly int $collectionId)
    {
        // One name per dispatch: a newer change always goes through every entry.
        $this->progress = "collections:rebuild:{$collectionId}:".bin2hex(random_bytes(8));
    }

    public function handle(EntryIndex $index): void
    {
        $collection = ContentCollection::query()->with('schema')->find($this->collectionId);

        if ($collection === null) {
            return;
        }

        if ($collection->holdsRecords()) {
            app(Records::class)->rebuild($collection);

            return;
        }

        $index->rebuild($collection, (int) Cache::get($this->progress, 0), function (int $id): void {
            Cache::put($this->progress, $id, now()->addDay());
        });
        Cache::forget($this->progress);
    }
}
