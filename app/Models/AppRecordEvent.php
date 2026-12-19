<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * One line of a record's history: who did what and when. Holds the names of
 * changed fields, never what was typed in them.
 *
 * @property int $id
 * @property int $record_id
 * @property int|null $user_id
 * @property string $event
 * @property array<string, mixed>|null $details
 * @property Carbon|null $created_at
 * @property-read User|null $actor
 */
class AppRecordEvent extends Model
{
    public const UPDATED_AT = null;

    public const CREATED = 'created';

    public const UPDATED = 'updated';

    public const MOVED = 'moved';

    protected $guarded = ['id'];

    protected $casts = ['details' => 'array'];

    /**
     * @return BelongsTo<User, $this>
     */
    public function actor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
