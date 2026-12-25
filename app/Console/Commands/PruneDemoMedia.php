<?php

namespace App\Console\Commands;

use App\Models\Media;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Deletes sample pictures that templates copied into demo/ on the public
 * disk and that no media item uses any more, such as the copies left
 * behind when the database is reset and a template is installed again.
 */
class PruneDemoMedia extends Command
{
    public const DIRECTORY = 'demo';

    protected $signature = 'press:prune-demo-media {--dry-run : List the files without deleting them}';

    protected $description = 'Delete template sample pictures that no media item uses';

    public function handle(): int
    {
        $disk = Storage::disk('public');
        // A picture in use keeps its smaller copies too.
        $used = Media::query()->where('disk', 'public')->where('path', 'like', self::DIRECTORY.'/%')->get()
            ->flatMap(fn (Media $media): array => $media->filePaths())
            ->flip();
        $unused = array_values(array_filter($disk->allFiles(self::DIRECTORY), fn (string $path) => ! $used->has($path)));

        if ($unused === []) {
            $this->info('No unused sample pictures.');

            return self::SUCCESS;
        }

        foreach ($unused as $path) {
            $this->line($path);
        }

        if ($this->option('dry-run')) {
            $this->info(count($unused).' unused sample pictures (nothing deleted).');

            return self::SUCCESS;
        }

        $disk->delete($unused);

        foreach ($disk->directories(self::DIRECTORY) as $directory) {
            if ($disk->allFiles($directory) === []) {
                $disk->deleteDirectory($directory);
            }
        }

        $this->info('Deleted '.count($unused).' unused sample pictures.');

        return self::SUCCESS;
    }
}
