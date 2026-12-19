<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * Something that happened in a collection, saved together with the change
 * itself so automations never miss it (App\Services\Automations\Outbox).
 *
 * @property int $id
 * @property string $type
 * @property int $collection_id
 * @property string $subject_type
 * @property int $subject_id
 * @property array<string, mixed>|null $details
 * @property int|null $automation_id
 * @property string|null $once
 * @property int $depth
 * @property int|null $root_id
 * @property Carbon|null $created_at
 * @property Carbon|null $processed_at
 */
class AppEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $attributes = ['depth' => 0];

    protected $casts = ['details' => 'array', 'depth' => 'integer', 'processed_at' => 'datetime'];
}
