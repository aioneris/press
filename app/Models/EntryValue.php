<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A live entry's value for one filterable or sortable field. Derived from
 * the published version (App\Services\Collections\EntryIndex), never edited.
 *
 * @property int $entry_id
 * @property int $collection_id
 * @property string $field_key
 * @property string|null $string_value
 * @property string|null $number_value
 * @property string|null $date_value
 */
class EntryValue extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];
}
