<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One time an automation ran, for one event.
 *
 * @property int $id
 * @property int $automation_id
 * @property int $version_id
 * @property int $event_id
 * @property int $root_id
 * @property string $subject_type
 * @property int $subject_id
 * @property string $status
 * @property int $attempts
 * @property Carbon|null $next_at
 * @property string|null $locked_by
 * @property Carbon|null $locked_until
 * @property string|null $error
 * @property Carbon|null $created_at
 * @property Carbon|null $finished_at
 * @property-read Automation $automation
 * @property-read AutomationVersion $version
 * @property-read AppEvent $event
 */
class AutomationRun extends Model
{
    public const UPDATED_AT = null;

    public const WAITING = 'waiting';

    public const RUNNING = 'running';

    public const DONE = 'done';

    public const FAILED = 'failed';

    /** Ended without doing everything, for a reason that is not a fault. */
    public const STOPPED = 'stopped';

    protected $guarded = ['id'];

    protected $casts = ['attempts' => 'integer', 'next_at' => 'datetime', 'locked_until' => 'datetime', 'finished_at' => 'datetime'];

    /**
     * @return BelongsTo<Automation, $this>
     */
    public function automation(): BelongsTo
    {
        return $this->belongsTo(Automation::class);
    }

    /**
     * @return BelongsTo<AutomationVersion, $this>
     */
    public function version(): BelongsTo
    {
        return $this->belongsTo(AutomationVersion::class, 'version_id');
    }

    /**
     * @return BelongsTo<AppEvent, $this>
     */
    public function event(): BelongsTo
    {
        return $this->belongsTo(AppEvent::class, 'event_id');
    }

    /**
     * @return HasMany<AutomationStep, $this>
     */
    public function steps(): HasMany
    {
        return $this->hasMany(AutomationStep::class, 'run_id');
    }
}
