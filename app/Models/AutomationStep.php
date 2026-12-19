<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One action of a run, or one email of it. The unique run, position and
 * person keep an action from happening twice.
 *
 * @property int $id
 * @property int $run_id
 * @property int $position
 * @property int $user_id
 * @property string $action
 * @property string $status
 * @property string|null $note
 * @property-read User|null $person
 */
class AutomationStep extends Model
{
    public const DONE = 'done';

    public const SKIPPED = 'skipped';

    public const FAILED = 'failed';

    /** Handed to the mail server, no answer yet. */
    public const SENDING = 'sending';

    /** The worker stopped while sending: it may or may not have arrived. */
    public const UNSURE = 'unsure';

    protected $guarded = ['id'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function person(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
