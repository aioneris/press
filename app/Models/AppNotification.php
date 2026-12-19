<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A message in a member's account, such as "You are on the shortlist".
 * Goes when what it is about goes.
 *
 * @property int $id
 * @property int $user_id
 * @property int|null $run_id
 * @property int $position
 * @property string $subject_type
 * @property int $subject_id
 * @property string $text
 * @property string|null $url
 * @property Carbon|null $created_at
 * @property Carbon|null $read_at
 */
class AppNotification extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['read_at' => 'datetime'];

    public static function unread(User $user): int
    {
        return self::query()->where('user_id', $user->getKey())->whereNull('read_at')->count();
    }

    /**
     * Messages about things that are gone.
     *
     * @param  list<int>  $ids
     */
    public static function forget(string $subjectType, array $ids): void
    {
        self::query()->where('subject_type', $subjectType)->whereIn('subject_id', $ids)->delete();
    }
}
