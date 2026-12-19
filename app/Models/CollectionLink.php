<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One link of a relationship field: from a record, or from the live version
 * of an entry, to another record or entry. Derived (App\Services\Apps\Relationships).
 *
 * @property int $id
 * @property string $source_type "record" or "entry"
 * @property int $source_id
 * @property int $collection_id The source's collection.
 * @property string $field_key
 * @property string $target_type
 * @property int $target_id
 * @property int $position
 */
class CollectionLink extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];
}
