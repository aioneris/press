<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A record's value for one filterable or sortable field. Derived from the
 * record (App\Services\Apps\Records), never edited.
 *
 * @property int $record_id
 * @property int $collection_id
 * @property string $field_key
 */
class AppRecordValue extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];
}
