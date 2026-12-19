<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file or picture on a record, such as a CV. Always private: opened
 * through AppFileController, which checks the record's access rules on
 * every request. Never part of the media library.
 *
 * @property int $id
 * @property int|null $record_id
 * @property string $field_key
 * @property string $disk
 * @property string $path
 * @property string $filename
 * @property string $mime_type
 * @property int $size
 * @property-read AppRecord|null $record
 */
class AppFile extends Model
{
    protected $guarded = ['*'];

    protected $casts = ['size' => 'integer'];

    /**
     * @return BelongsTo<AppRecord, $this>
     */
    public function record(): BelongsTo
    {
        return $this->belongsTo(AppRecord::class, 'record_id');
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime_type, 'image/');
    }

    public function url(): string
    {
        return route('website.app.file', ['file' => $this->getKey()], false);
    }
}
