<?php

namespace App\Services\Operations;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

/**
 * Checks that the parts the website depends on are working. Results are
 * for administrators only: messages say what is wrong and what to do, never
 * hostnames, credentials or error details. The public /up endpoint stays a
 * bare "the application boots" check.
 */
class HealthChecks
{
    public const SCHEDULER_HEARTBEAT = 'health:scheduler';

    public const QUEUE_HEARTBEAT = 'health:queue';

    /** The scheduler runs every minute; allow for a slow run. */
    private const SCHEDULER_STALE_MINUTES = 3;

    /** The queue heartbeat is sent every five minutes. */
    private const QUEUE_STALE_MINUTES = 12;

    /**
     * @return list<array{key: string, label: string, status: 'ok'|'warning'|'failed'|'off', message: string}>
     */
    public function run(): array
    {
        return [
            $this->guard('database', 'Database', fn () => $this->database()),
            $this->guard('cache', 'Cache', fn () => $this->cache()),
            $this->guard('storage', 'File storage', fn () => $this->storage()),
            $this->guard('scheduler', 'Scheduler', fn () => $this->scheduler()),
            $this->guard('queue', 'Queue', fn () => $this->queue()),
            $this->guard('ssr', 'Server-side rendering', fn () => $this->ssr()),
        ];
    }

    public function healthy(): bool
    {
        return collect($this->run())->doesntContain(fn (array $check) => $check['status'] === 'failed');
    }

    /**
     * What automations need and is not running, in words for staff.
     *
     * @return list<string>
     */
    public function backgroundProblems(): array
    {
        $checks = [$this->guard('scheduler', 'Scheduler', fn () => $this->scheduler()), $this->guard('queue', 'Queue', fn () => $this->queue())];

        return array_values(array_map(
            fn (array $check) => "{$check['label']}: {$check['message']}",
            array_filter($checks, fn (array $check) => $check['status'] === 'failed' || ($check['status'] === 'warning' && ! Cache::has($check['key'] === 'queue' ? self::QUEUE_HEARTBEAT : self::SCHEDULER_HEARTBEAT))),
        ));
    }

    /** Called by the scheduler every minute. */
    public static function recordSchedulerHeartbeat(): void
    {
        Cache::forever(self::SCHEDULER_HEARTBEAT, now()->toIso8601String());
    }

    /**
     * @param  callable(): array{0: string, 1: string}  $check
     * @return array{key: string, label: string, status: 'ok'|'warning'|'failed'|'off', message: string}
     */
    private function guard(string $key, string $label, callable $check): array
    {
        try {
            [$status, $message] = $check();
        } catch (Throwable $e) {
            report($e);
            [$status, $message] = ['failed', 'The check could not run. Details are in the application log.'];
        }

        return ['key' => $key, 'label' => $label, 'status' => $status, 'message' => $message];
    }

    /** @return array{0: string, 1: string} */
    private function database(): array
    {
        DB::connection()->getPdo();
        DB::select('select 1');

        return ['ok', 'Connected.'];
    }

    /** @return array{0: string, 1: string} */
    private function cache(): array
    {
        $key = 'health:probe:'.Str::random(8);
        Cache::put($key, 'ok', 60);
        $read = Cache::get($key);
        Cache::forget($key);

        return $read === 'ok' ? ['ok', 'Reading and writing work.'] : ['failed', 'Values written to the cache cannot be read back.'];
    }

    /** @return array{0: string, 1: string} */
    private function storage(): array
    {
        $disks = array_unique(array_filter([config('cms.media.public_disk'), config('cms.media.private_disk'), 'local']));

        foreach ($disks as $disk) {
            $path = '.health-check-'.Str::random(12).'.txt';
            $storage = Storage::disk($disk);

            if (! $storage->put($path, 'ok') || $storage->get($path) !== 'ok') {
                return ['failed', "Files cannot be saved to the \"{$disk}\" disk. Check its folder permissions or bucket settings."];
            }

            $storage->delete($path);
        }

        return ['ok', 'Files can be saved and read on '.implode(', ', $disks).'.'];
    }

    /** @return array{0: string, 1: string} */
    private function scheduler(): array
    {
        $last = $this->heartbeat(self::SCHEDULER_HEARTBEAT);

        if ($last === null) {
            return ['warning', 'No run seen yet. Add the cron entry that runs "php artisan schedule:run" every minute.'];
        }

        return $last->diffInMinutes(now()) > self::SCHEDULER_STALE_MINUTES
            ? ['failed', 'Last ran '.$last->diffForHumans().'. Scheduled publishing and clean-up are not running.']
            : ['ok', 'Last ran '.$last->diffForHumans().'.'];
    }

    /** @return array{0: string, 1: string} */
    private function queue(): array
    {
        $connection = (string) config('queue.default');

        if ($connection === 'sync') {
            return ['ok', 'Jobs run straight away (no queue worker needed).'];
        }

        $failed = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        $last = $this->heartbeat(self::QUEUE_HEARTBEAT);
        $note = $failed > 0 ? " {$failed} failed ".Str::plural('job', $failed).' to look at.' : '';

        if ($last === null) {
            return ['warning', 'No job processed yet. Make sure a queue worker is running.'.$note];
        }

        if ($last->diffInMinutes(now()) > self::QUEUE_STALE_MINUTES) {
            return ['failed', 'Last job processed '.$last->diffForHumans().'. Start or restart the queue worker; e-mails are waiting.'.$note];
        }

        return [$failed > 0 ? 'warning' : 'ok', 'Last job processed '.$last->diffForHumans().'.'.$note];
    }

    /** @return array{0: string, 1: string} */
    private function ssr(): array
    {
        if (! config('inertia.ssr.enabled')) {
            return ['off', 'Turned off: pages are rendered in the browser.'];
        }

        $url = rtrim((string) config('inertia.ssr.url'), '/').'/health';

        try {
            $ok = Http::timeout(2)->connectTimeout(1)->get($url)->successful();
        } catch (Throwable) {
            $ok = false;
        }

        return $ok
            ? ['ok', 'The rendering server is answering.']
            : ['warning', 'The rendering server is not answering, so pages fall back to rendering in the browser. Start "php artisan inertia:start-ssr".'];
    }

    private function heartbeat(string $key): ?CarbonImmutable
    {
        $value = Cache::get($key);

        return is_string($value) ? CarbonImmutable::parse($value) : null;
    }
}
