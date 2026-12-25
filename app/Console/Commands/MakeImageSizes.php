<?php

namespace App\Console\Commands;

use App\Enums\MediaVisibility;
use App\Models\Media;
use App\Services\Media\ImageSizes;
use Illuminate\Console\Command;

/**
 * Smaller copies of the pictures uploaded before Press made them. Safe to
 * run again: a picture that has its copies is left alone.
 */
class MakeImageSizes extends Command
{
    protected $signature = 'media:make-sizes';

    protected $description = 'Make smaller copies of public pictures that do not have them yet, so phones load smaller pictures';

    public function handle(ImageSizes $sizes): int
    {
        $made = 0;
        $pictures = 0;

        Media::query()
            ->where('visibility', MediaVisibility::Public->value)
            ->where('width', '>', min(ImageSizes::WIDTHS))
            ->whereIn('mime_type', ['image/jpeg', 'image/png', 'image/webp'])
            ->chunkById(50, function ($chunk) use ($sizes, &$made, &$pictures): void {
                foreach ($chunk as $media) {
                    $files = $sizes->make($media);
                    $made += count($files);
                    $pictures += $files === [] ? 0 : 1;
                }
            });

        $this->components->info("Made {$made} smaller ".($made === 1 ? 'copy' : 'copies')." of {$pictures} ".($pictures === 1 ? 'picture' : 'pictures').'.');

        return self::SUCCESS;
    }
}
