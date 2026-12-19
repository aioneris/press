<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * What an automation does, as checked by App\Services\Automations\Definition.
 * Never changed once saved.
 *
 * @property int $id
 * @property int $automation_id
 * @property int|null $created_by
 * @property array{trigger: array<string, mixed>, conditions: list<array<string, mixed>>, actions: list<array<string, mixed>>} $definition
 */
class AutomationVersion extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['definition' => 'array'];
}
