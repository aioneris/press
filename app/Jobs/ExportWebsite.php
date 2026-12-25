<?php

namespace App\Jobs;

use App\Models\User;
use App\Services\Portability\SiteExporter;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Builds a website export in the background (exports with every picture
 * can take a while) and keeps it in private storage for download from
 * Settings › Import and export. Old exports are removed after a week.
 *
 * Until it is there, a small file beside the exports says how far it is, for
 * the page to show. Deleting that file before it starts calls it off.
 */
class ExportWebsite implements ShouldQueue
{
    use Queueable;

    public const DISK = 'local';

    public const DIRECTORY = 'exports';

    public const FILE_PATTERN = '/^press-by-c-(?:export|pages)-\d{4}-\d{2}-\d{2}-\d{6}-[a-z0-9]{8}\.zip$/';

    public const UNFINISHED = 'exports/unfinished';

    public const KEEP_DAYS = 7;

    public const WAITING = 'waiting';

    public const RUNNING = 'running';

    public const FAILED = 'failed';

    public int $tries = 1;

    public int $timeout = 1800;

    /**
     * @param  array{pages?: list<int>, posts?: list<int>, collections?: list<int>, design?: bool, settings?: bool, pricing?: bool}|null  $only  What to export; the whole website when null.
     * @param  string|null  $ticket  See begin().
     */
    public function __construct(public readonly int $userId, public readonly bool $withMedia = true, public readonly ?array $only = null, public readonly ?string $ticket = null) {}

    /**
     * Queue an export that the page shows from now on.
     *
     * @param  array{pages?: list<int>, posts?: list<int>, collections?: list<int>, design?: bool, settings?: bool, pricing?: bool}|null  $only
     */
    public static function begin(User $user, bool $withMedia, ?array $only): void
    {
        $ticket = Str::lower((string) Str::ulid());
        self::note($ticket, self::WAITING, $only === null, $user->name);

        try {
            self::dispatch($user->getKey(), $withMedia, $only, $ticket);
        } catch (Throwable $e) {
            // It never reached the queue, or it ran at once and failed().
            self::forget($ticket, self::WAITING);

            throw $e;
        }
    }

    public function handle(SiteExporter $exporter): void
    {
        $user = User::query()->find($this->userId);
        $ticket = $this->ticket ?? null;

        if ($ticket !== null && self::read($ticket) === null) {
            return;
        }

        if ($user === null) {
            $ticket === null ?: self::forget($ticket);

            return;
        }

        $ticket === null ?: self::note($ticket, self::RUNNING, $this->only === null, $user->name);

        $path = $exporter->export($user, $this->withMedia, $this->only);

        try {
            $name = 'press-by-c-'.($this->only === null ? 'export' : 'pages').'-'.now()->format('Y-m-d-His').'-'.Str::lower(Str::random(8)).'.zip';
            $stream = fopen($path, 'rb');
            Storage::disk(self::DISK)->writeStream(self::DIRECTORY.'/'.$name, $stream);

            if (is_resource($stream)) {
                fclose($stream);
            }
        } finally {
            @unlink($path);
        }

        $ticket === null ?: self::forget($ticket);
    }

    public function failed(?Throwable $e): void
    {
        $ticket = $this->ticket ?? null;
        $note = $ticket === null ? null : self::read($ticket);

        if ($ticket !== null && $note !== null) {
            self::note($ticket, self::FAILED, $note['whole'], $note['by']);
        }
    }

    /**
     * Exports that were asked for and are not there yet, oldest first.
     *
     * @return list<array{ticket: string, state: string, whole: bool, by: string, at: int}>
     */
    public static function unfinished(): array
    {
        $found = [];

        foreach (Storage::disk(self::DISK)->files(self::UNFINISHED) as $path) {
            $ticket = basename($path, '.json');
            $note = self::read($ticket);

            if ($note !== null) {
                // The worker was stopped in the middle, so nobody came back to say so.
                $stuck = $note['state'] === self::RUNNING && $note['at'] < now()->subMinutes(35)->getTimestamp();
                $found[] = ['ticket' => $ticket, 'state' => $stuck ? self::FAILED : $note['state']] + $note;
            }
        }

        usort($found, fn (array $a, array $b) => $a['ticket'] <=> $b['ticket']);

        return $found;
    }

    /**
     * Call off an export that waits, or take a failed one off the list.
     *
     * @param  string|null  $state  Only while it is in this state.
     */
    public static function forget(string $ticket, ?string $state = null): void
    {
        $note = self::read($ticket);

        if ($note !== null && ($state === null || $note['state'] === $state)) {
            Storage::disk(self::DISK)->delete(self::path($ticket));
        }
    }

    /**
     * @return array{state: string, whole: bool, by: string, at: int}|null
     */
    private static function read(string $ticket): ?array
    {
        $note = preg_match('/^[0-9a-z]{26}$/', $ticket) === 1 ? json_decode((string) Storage::disk(self::DISK)->get(self::path($ticket)), true) : null;

        return is_array($note) ? ['state' => (string) ($note['state'] ?? self::WAITING), 'whole' => (bool) ($note['whole'] ?? true), 'by' => (string) ($note['by'] ?? ''), 'at' => (int) ($note['at'] ?? 0)] : null;
    }

    private static function note(string $ticket, string $state, bool $whole, string $by): void
    {
        Storage::disk(self::DISK)->put(self::path($ticket), (string) json_encode(['state' => $state, 'whole' => $whole, 'by' => $by, 'at' => now()->getTimestamp()]));
    }

    private static function path(string $ticket): string
    {
        return self::UNFINISHED.'/'.$ticket.'.json';
    }

    /**
     * Delete exports older than a week. Run daily by the scheduler.
     */
    public static function prune(): int
    {
        $disk = Storage::disk(self::DISK);
        $deleted = 0;

        foreach ([...$disk->files(self::DIRECTORY), ...$disk->files(self::UNFINISHED)] as $file) {
            if ($disk->lastModified($file) < now()->subDays(self::KEEP_DAYS)->getTimestamp()) {
                $disk->delete($file);
                $deleted++;
            }
        }

        return $deleted;
    }
}
