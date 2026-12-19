<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One version of a collection's field definitions. Changing the fields adds
 * a version; earlier ones are kept, so a key's type is never reused for
 * something else.
 *
 * @property int $id
 * @property int $collection_id
 * @property int $version
 * @property list<array<string, mixed>> $fields
 * @property int|null $created_by
 */
class CollectionSchema extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected $casts = ['fields' => 'array', 'version' => 'integer'];

    protected static function booted(): void
    {
        static::updating(function (): void {
            throw new LogicException('Collection schemas are immutable.');
        });
    }
}
