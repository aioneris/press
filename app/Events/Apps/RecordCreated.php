<?php

namespace App\Events\Apps;

use App\Models\AppRecord;
use App\Models\User;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * A record was made, by a member, a guest or staff.
 */
final class RecordCreated implements ShouldDispatchAfterCommit
{
    use Dispatchable;

    public function __construct(public readonly AppRecord $record, public readonly ?User $actor) {}
}
