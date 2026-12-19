<?php

namespace App\Events\Apps;

use App\Models\AppRecord;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A record moved from one status to another.
 */
final class RecordStatusChanged implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(
        public readonly AppRecord $record,
        public readonly ?string $from,
        public readonly string $to,
        public readonly ?User $actor,
    ) {}
}
