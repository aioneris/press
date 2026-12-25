<?php

namespace App\Services\Media;

use App\Enums\MediaVisibility;
use App\Models\Media;
use GdImage;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Throwable;

/**
 * Smaller copies of public pictures, kept next to them (photo-960w.jpg), so
 * a phone loads a picture the size of its screen instead of the full one
 * (Media::srcset()). Made when a picture is uploaded or made public, and
 * for older pictures by `php artisan media:make-sizes`.
 *
 * A copy that cannot be made is left out: the page then offers the full
 * picture, as before. Nothing here ever stops an upload.
 */
final class ImageSizes
{
    /** The widths of the copies, each made only for a picture wider than it. */
    public const WIDTHS = [480, 960, 1600];

    private const TYPES = ['image/jpeg', 'image/png', 'image/webp'];

    /** A little lower than the uploaded picture (90): small copies are viewed small. */
    private const QUALITY = 82;

    /** Whether this picture should have smaller copies at all. */
    public function applies(Media $media): bool
    {
        return $media->visibility === MediaVisibility::Public
            && in_array($media->mime_type, self::TYPES, true)
            && $media->width !== null && $media->height !== null
            && $this->wanted($media) !== []
            && extension_loaded('gd');
    }

    /**
     * Make the copies the picture is missing and remember them.
     *
     * @param  string|null  $contents  The picture, when the caller has it already.
     * @return list<string> The files written now
     */
    public function make(Media $media, ?string $contents = null): array
    {
        if (! $this->applies($media)) {
            return [];
        }

        $have = $media->widths ?? [];
        $missing = array_values(array_diff($this->wanted($media), $have));

        if ($missing === []) {
            return [];
        }

        $written = [];
        $image = null;

        try {
            $contents ??= Storage::disk($media->disk)->get($media->path);
            $image = is_string($contents) ? @imagecreatefromstring($contents) : false;

            if (! $image instanceof GdImage) {
                return [];
            }

            foreach ($missing as $width) {
                $height = max(1, (int) round($media->height * $width / $media->width));
                $small = imagescale($image, $width, $height, IMG_BICUBIC);

                if (! $small instanceof GdImage) {
                    continue;
                }

                $path = $media->widthPath($width);

                if (Storage::disk($media->disk)->put($path, $this->encode($small, $media->mime_type), $this->options($media->disk))) {
                    $written[] = $path;
                    $have[] = $width;
                }
            }
        } catch (Throwable $e) {
            Log::warning('Smaller copies of a picture could not be made', ['media' => $media->getKey(), 'error' => $e->getMessage()]);
        }

        if ($written !== []) {
            sort($have);
            $media->forceFill(['widths' => array_values(array_unique($have))])->save();
        }

        return $written;
    }

    /**
     * @return list<int>
     */
    private function wanted(Media $media): array
    {
        return array_values(array_filter(self::WIDTHS, fn (int $width): bool => $width < (int) $media->width));
    }

    private function encode(GdImage $image, string $mime): string
    {
        ob_start();

        try {
            match ($mime) {
                'image/jpeg' => imagejpeg($image, null, self::QUALITY),
                'image/png' => imagesavealpha($image, true) && imagepng($image, null, 6),
                'image/webp' => imagewebp($image, null, self::QUALITY),
                default => throw new InvalidArgumentException("No smaller copies of [{$mime}]."),
            };

            return (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }
    }

    /**
     * As for the picture itself (MediaUploader::store()): buckets get no
     * per-file ACL.
     *
     * @return array<string, string>
     */
    private function options(string $disk): array
    {
        return config("filesystems.disks.{$disk}.driver") === 's3' ? [] : ['visibility' => 'public'];
    }
}
