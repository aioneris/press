<?php

namespace App\Models;

use App\Enums\MediaVisibility;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

/**
 * An uploaded file. Files are created only through MediaUploader, which
 * validates the actual file contents; only descriptive fields are fillable.
 *
 * @property int $id
 * @property string $disk
 * @property string $path
 * @property string $filename
 * @property string $mime_type
 * @property string $extension
 * @property int $size
 * @property int|null $width
 * @property int|null $height
 * @property string|null $alt_text
 * @property string|null $caption
 * @property MediaVisibility $visibility
 * @property string|null $checksum
 * @property int|null $uploaded_by
 * @property bool $awaits_approval A member's file, private until an editor publishes what it belongs to.
 */
class Media extends Model
{
    use HasFactory;

    protected $table = 'media';

    protected $fillable = ['alt_text', 'caption'];

    protected $casts = [
        'visibility' => MediaVisibility::class,
        'awaits_approval' => 'boolean',
        'size' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
    ];

    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * @return HasMany<MediaReference, $this>
     */
    public function references(): HasMany
    {
        return $this->hasMany(MediaReference::class);
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime_type, 'image/');
    }

    public function isInUse(): bool
    {
        return $this->references()->exists();
    }

    /**
     * Public URL for public media; a short-lived signed URL for private media.
     */
    public function url(): string
    {
        if ($this->visibility === MediaVisibility::Public) {
            // A bucket whose settings were removed has no disk any more.
            if (! is_array(config('filesystems.disks.'.$this->disk))) {
                return '';
            }

            $url = Storage::disk($this->disk)->url($this->path);
            $base = rtrim((string) config('app.url'), '/');

            // Files on this server get a site-relative address ("/storage/..."), so pictures load
            // whichever address the site is opened at (localhost, 127.0.0.1:8000, a LAN IP).
            // Cloud buckets keep their full address.
            return $base !== '' && str_starts_with($url, $base.'/') ? substr($url, strlen($base)) : $url;
        }

        return URL::temporarySignedRoute(
            'media.private',
            now()->addMinutes((int) config('cms.media.private_url_ttl_minutes', 30)),
            ['media' => $this->id],
        );
    }
}
