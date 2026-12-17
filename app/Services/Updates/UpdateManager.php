<?php

namespace App\Services\Updates;

use App\Models\Setting;
use App\Models\SystemUpdate;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\PhpExecutableFinder;

/**
 * Updates an installation that was cloned with git to a newer GitHub release.
 *
 * Only super admins can start an update, only to the latest published
 * release, and only when every pre-flight check passes (git checkout,
 * composer found, nothing else running). The steps run in a
 * background `php artisan cms:update` so a slow composer install cannot time
 * out a web request; the admin page follows the log as it is written.
 *
 * The site's own changes survive: every file changed here since the
 * installed release (edited, added or deleted, committed or not) is copied
 * aside first, and after the switch the ones the person chose to keep are
 * put back. The rest take the release's version. One repository, the same
 * update button, and no second copy of the code to maintain.
 *
 * While it runs the site shows its maintenance page (super admins can still
 * get in). If a step fails before the database is migrated, the code goes
 * back to the commit it started from, with every local change restored.
 * Migrations are never rolled back.
 */
class UpdateManager
{
    public const RELEASE_CACHE = 'cms-update:latest-release';

    public const LOCK = 'cms-update:running';

    public const WAITING_CACHE = 'cms-update:waiting';

    private const TAG_PATTERN = '/^[A-Za-z0-9][A-Za-z0-9._\-]{0,99}$/';

    /**
     * Where official Press by C releases are published.
     */
    public const OFFICIAL_REPOSITORY = 'aioneris/press';

    private const REPOSITORY_PATTERN = '/^[A-Za-z0-9_.\-]+\/[A-Za-z0-9_.\-]+$/';

    /** GitHub lists at most this many files when comparing two tags. */
    private const COMPARE_FILE_LIMIT = 300;

    /** @var list<array{path: string, change: string}>|null */
    private ?array $localChanges = null;

    public function __construct(private readonly AuditLogger $audit) {}

    // ---------------------------------------------------------------------
    // Settings
    // ---------------------------------------------------------------------

    /**
     * GitHub "owner/name": the saved setting (for a fork), else the
     * official repository. Releases are checked and fetched from here, not
     * from the checkout's own remotes.
     */
    public function repository(): ?string
    {
        $saved = trim((string) Setting::getValue('updates.repository', ''));

        if ($saved === '') {
            return self::OFFICIAL_REPOSITORY;
        }

        return preg_match(self::REPOSITORY_PATTERN, $saved) === 1 ? $saved : null;
    }

    public function buildsAssets(): bool
    {
        return Setting::getBooleanValue('updates.build_assets', true);
    }

    // ---------------------------------------------------------------------
    // Versions
    // ---------------------------------------------------------------------

    /**
     * The release tag the code is on or after, e.g. "v1.2.0".
     */
    public function currentVersion(): ?string
    {
        return $this->git(['describe', '--tags', '--abbrev=0']);
    }

    /**
     * Like currentVersion() but shows local commits, e.g. "v1.2.0-3-gabc1234".
     */
    public function currentBuild(): ?string
    {
        return $this->git(['describe', '--tags', '--always']);
    }

    public function headCommit(): ?string
    {
        return $this->git(['rev-parse', 'HEAD']);
    }

    /**
     * The latest published (non-draft, non-prerelease) GitHub release.
     *
     * @return array{tag: string, name: string, notes: string, url: string, published_at: string|null}|null
     */
    public function latestRelease(bool $fresh = false): ?array
    {
        if ($fresh) {
            $this->forgetRelease();
        }

        $repository = $this->repository();

        if ($repository === null) {
            return null;
        }

        $release = Cache::remember(self::RELEASE_CACHE, now()->addMinutes(30), function () use ($repository) {
            $request = Http::acceptJson()->connectTimeout(3)->timeout(5)->withHeaders(['User-Agent' => 'Press by C-Updater', 'X-GitHub-Api-Version' => '2022-11-28']);
            $token = trim((string) Setting::getValue('updates.token', ''));

            if ($token !== '') {
                $request = $request->withToken($token);
            }

            // GitHub being slow or unreachable must never break the admin
            // page that asks; the release is simply unknown for now.
            try {
                $response = $request->get("https://api.github.com/repos/{$repository}/releases/latest");
            } catch (ConnectionException) {
                return false;
            }

            if (! $response->successful() || ! is_string($response->json('tag_name'))) {
                return false;
            }

            return [
                'tag' => (string) $response->json('tag_name'),
                'name' => (string) ($response->json('name') ?: $response->json('tag_name')),
                'notes' => (string) $response->json('body'),
                'url' => (string) $response->json('html_url'),
                'published_at' => $response->json('published_at'),
            ];
        });

        return is_array($release) && preg_match(self::TAG_PATTERN, $release['tag']) === 1 ? $release : null;
    }

    /**
     * Whether a newer release is known to be waiting. Reads only the cache
     * (set by refreshWaiting()), so menus can ask on every page load
     * without calling GitHub.
     */
    public function updateWaiting(): bool
    {
        return Cache::get(self::WAITING_CACHE) === true;
    }

    /**
     * Looks up the latest release and remembers whether it is newer than
     * the installed version. The scheduler runs this hourly (cms:update --check).
     */
    public function refreshWaiting(bool $fresh = false): bool
    {
        $release = $this->latestRelease($fresh);
        $waiting = $release !== null && $this->isNewer($release['tag'], $this->currentVersion());

        Cache::put(self::WAITING_CACHE, $waiting, now()->addDay());

        return $waiting;
    }

    public function isNewer(string $tag, ?string $current): bool
    {
        if ($current === null) {
            return true;
        }

        return version_compare(ltrim($tag, 'vV'), ltrim($current, 'vV'), '>');
    }

    // ---------------------------------------------------------------------
    // Checks
    // ---------------------------------------------------------------------

    /**
     * @return list<array{label: string, ok: bool, detail: string}>
     */
    public function preflight(): array
    {
        $checks = [];
        $add = function (string $label, bool $ok, string $detail) use (&$checks): void {
            $checks[] = ['label' => $label, 'ok' => $ok, 'detail' => $detail];
        };

        $canRun = function_exists('proc_open');
        $add('Can run commands', $canRun, $canRun ? 'proc_open is available.' : 'proc_open is disabled in PHP.');

        $isRepo = $canRun && $this->git(['rev-parse', '--is-inside-work-tree']) === 'true';
        $add('Installed with git', $isRepo, $isRepo ? 'This site is a git checkout.' : 'Updates need a site installed with git clone.');

        // Local changes no longer block an update: they are listed, and
        // kept unless the person unticks them (see localChanges()).
        $changes = $isRepo ? $this->localChanges() : [];
        $add('Your changes', true, $this->localChangesDetail($changes));

        $repository = $this->repository();
        $add('Release source', $repository !== null, $repository !== null ? 'github.com/'.$repository : 'Set the GitHub repository below.');

        $composer = $this->composer();
        $add('Composer', $composer !== null, $composer !== null ? 'Found.' : 'Composer was not found. Set its path below.');

        if ($this->buildsAssets()) {
            $npm = $this->binary('npm', 'updates.npm_path');
            $add('Node and npm', $npm !== null, $npm !== null ? 'Found, for building the website assets.' : 'npm was not found. Set its path or turn off asset building.');
        }

        $writable = is_writable($this->root()) && is_writable(storage_path());
        $add('Files are writable', $writable, $writable ? 'The web server can write the code folder.' : 'The web server cannot write the code folder.');

        $busy = SystemUpdate::query()->whereIn('status', [SystemUpdate::PENDING, SystemUpdate::RUNNING])->exists();
        $add('No update running', ! $busy, $busy ? 'Another update is in progress.' : 'Ready.');

        return $checks;
    }

    // ---------------------------------------------------------------------
    // Local changes
    // ---------------------------------------------------------------------

    /**
     * Files this site changed since the installed release: edited, added
     * or deleted, committed or not. Ignored files (uploads, vendor, .env)
     * never count.
     *
     * @return list<array{path: string, change: string}> change: modified|added|deleted
     */
    public function localChanges(): array
    {
        if ($this->localChanges !== null) {
            return $this->localChanges;
        }

        $base = $this->currentVersion() ?? 'HEAD';
        $changes = [];

        // The release against the working tree: covers local commits and
        // uncommitted edits alike. Without renames, a move is delete + add.
        $diff = $this->git(['-c', 'core.quotePath=false', 'diff', '--name-status', '--no-renames', $base, '--']) ?? '';

        foreach (preg_split('/\R/', $diff) ?: [] as $line) {
            if (preg_match('/^([AMDT])\S*\t(.+)$/', trim($line, "\r"), $m) === 1 && $this->isSafePath($m[2])) {
                $changes[$m[2]] = ['path' => $m[2], 'change' => match ($m[1]) {
                    'A' => 'added',
                    'D' => 'deleted',
                    default => 'modified',
                }];
            }
        }

        $untracked = $this->git(['-c', 'core.quotePath=false', 'ls-files', '--others', '--exclude-standard']) ?? '';

        foreach (preg_split('/\R/', $untracked) ?: [] as $line) {
            $path = trim($line);

            if ($path !== '' && $this->isSafePath($path)) {
                $changes[$path] ??= ['path' => $path, 'change' => 'added'];
            }
        }

        ksort($changes);

        return $this->localChanges = array_values($changes);
    }

    /**
     * Files the release changes compared with the installed one, from
     * GitHub. Null when unknown (no tag, GitHub unreachable, or more files
     * than GitHub lists).
     *
     * @return list<string>|null
     */
    public function incomingChanges(string $tag): ?array
    {
        $base = $this->currentVersion();
        $repository = $this->repository();

        if ($base === null || $repository === null || preg_match(self::TAG_PATTERN, $base) !== 1 || preg_match(self::TAG_PATTERN, $tag) !== 1) {
            return null;
        }

        $files = Cache::remember("cms-update:compare:{$repository}:{$base}...{$tag}", now()->addMinutes(30), function () use ($repository, $base, $tag) {
            $request = Http::acceptJson()->connectTimeout(3)->timeout(10)->withHeaders(['User-Agent' => 'Press by C-Updater', 'X-GitHub-Api-Version' => '2022-11-28']);
            $token = trim((string) Setting::getValue('updates.token', ''));

            if ($token !== '') {
                $request = $request->withToken($token);
            }

            try {
                $response = $request->get("https://api.github.com/repos/{$repository}/compare/".rawurlencode($base).'...'.rawurlencode($tag));
            } catch (ConnectionException) {
                return false;
            }

            $listed = $response->json('files');

            if (! $response->successful() || ! is_array($listed) || count($listed) >= self::COMPARE_FILE_LIMIT) {
                return false;
            }

            $paths = [];

            foreach ($listed as $file) {
                foreach ([$file['filename'] ?? null, $file['previous_filename'] ?? null] as $path) {
                    if (is_string($path) && $path !== '') {
                        $paths[$path] = true;
                    }
                }
            }

            return array_keys($paths);
        });

        return is_array($files) ? $files : null;
    }

    /**
     * The local changes, each flagged with whether the release changes the
     * same file (null: unknown), for the person to choose what to keep.
     *
     * @return list<array{path: string, change: string, incoming: bool|null}>
     */
    public function reviewChanges(string $tag): array
    {
        $changes = $this->localChanges();

        if ($changes === []) {
            return [];
        }

        $incoming = $this->incomingChanges($tag);
        $incoming = $incoming === null ? null : array_flip($incoming);

        return array_map(fn (array $change) => $change + [
            'incoming' => $incoming === null ? null : isset($incoming[$change['path']]),
        ], $changes);
    }

    /**
     * Copy every changed file aside before the code switches, so nothing
     * is lost whatever is kept (and a failed update can put it all back).
     *
     * @param  list<array{path: string, change: string}>  $changes
     */
    private function saveChanges(SystemUpdate $update, array $changes): void
    {
        if ($changes === []) {
            $update->appendLog('No local changes to keep.');

            return;
        }

        $update->forceFill(['step' => 'Saving your changes'])->save();
        $dir = $this->backupDir($update);
        $update->appendLog('→ Saving a copy of '.count($changes).' changed '.(count($changes) === 1 ? 'file' : 'files').' to '.str_replace($this->root().'/', '', $dir));

        File::ensureDirectoryExists($dir.'/files');

        foreach ($changes as $change) {
            $from = $this->checkoutPath($change['path']);

            if ($change['change'] === 'deleted' || ! is_file($from)) {
                continue;
            }

            $to = $dir.'/files/'.$change['path'];
            File::ensureDirectoryExists(dirname($to));

            if (! @copy($from, $to)) {
                throw new UpdateStepFailed("Could not save a copy of {$change['path']}.");
            }

            @chmod($to, fileperms($from) & 0777);
        }

        File::put($dir.'/changes.json', (string) json_encode($changes, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }

    /**
     * After the switch: put back the files the person kept; the others
     * now have the release's version (a file only added here is removed).
     *
     * @param  list<array{path: string, change: string}>  $changes
     */
    private function keepChanges(SystemUpdate $update, array $changes): void
    {
        if ($changes === []) {
            return;
        }

        $keep = array_flip($update->kept_files ?? array_column($changes, 'path'));
        $kept = [];
        $replaced = [];

        foreach ($changes as $change) {
            if (isset($keep[$change['path']])) {
                $this->restoreChange($update, $change);
                $kept[] = $change['path'];

                continue;
            }

            $target = $this->checkoutPath($change['path']);

            if ($change['change'] === 'added' && is_file($target) && ! $this->tracked($change['path'])) {
                @unlink($target);
            }

            $replaced[] = $change['path'];
        }

        if ($kept !== []) {
            $update->appendLog('Kept your version of '.count($kept).' '.(count($kept) === 1 ? 'file' : 'files').': '.implode(', ', $kept));
        }

        if ($replaced !== []) {
            $update->appendLog('Took the release version of '.count($replaced).' '.(count($replaced) === 1 ? 'file' : 'files').' (your copies are saved): '.implode(', ', $replaced));
        }
    }

    /**
     * Put one saved change back: the saved copy, or the deletion.
     *
     * @param  array{path: string, change: string}  $change
     */
    private function restoreChange(SystemUpdate $update, array $change): void
    {
        $target = $this->checkoutPath($change['path']);

        if ($change['change'] === 'deleted') {
            if (is_file($target)) {
                @unlink($target);
            }

            return;
        }

        $saved = $this->backupDir($update).'/files/'.$change['path'];

        if (! is_file($saved)) {
            return;
        }

        File::ensureDirectoryExists(dirname($target));

        if (! @copy($saved, $target)) {
            throw new UpdateStepFailed("Could not put back {$change['path']}.");
        }

        @chmod($target, fileperms($saved) & 0777);
    }

    private function tracked(string $path): bool
    {
        return $this->git(['ls-files', '--error-unmatch', '--', $path]) !== null;
    }

    /**
     * Relative paths inside the checkout only: no absolute paths, no "..".
     */
    private function isSafePath(string $path): bool
    {
        return $path !== ''
            && ! str_contains($path, "\0")
            && ! str_starts_with($path, '/')
            && ! in_array('..', explode('/', $path), true);
    }

    private function checkoutPath(string $path): string
    {
        if (! $this->isSafePath($path)) {
            throw new UpdateStepFailed("Refusing to touch {$path}: it is outside the code folder.");
        }

        return $this->root().'/'.$path;
    }

    /**
     * Inside the checkout's storage folder (ignored by git, so never part
     * of a change list or an update).
     */
    private function backupDir(SystemUpdate $update): string
    {
        return $this->root().'/storage/app/private/updates/'.$update->getKey();
    }

    /**
     * The git checkout to update: this installation unless configured.
     */
    private function root(): string
    {
        $path = config('cms.updates.path');

        return is_string($path) && $path !== '' ? rtrim($path, '/') : base_path();
    }

    // ---------------------------------------------------------------------
    // Running
    // ---------------------------------------------------------------------

    /**
     * Queue an update to the latest release and start it in the background.
     */
    /**
     * @param  list<string>|null  $keep  Changed files to keep (see localChanges()); null keeps them all.
     */
    public function start(User $actor, string $tag, ?array $keep = null): SystemUpdate
    {
        if (! $actor->isSuperAdmin()) {
            throw new AuthorizationException('Only super admins can update the website.');
        }

        $release = $this->latestRelease();

        if ($release === null || $release['tag'] !== $tag) {
            throw ValidationException::withMessages(['tag' => 'You can only update to the latest published release.']);
        }

        if (! $this->isNewer($tag, $this->currentVersion())) {
            throw ValidationException::withMessages(['tag' => 'This release is already installed.']);
        }

        $failed = array_filter($this->preflight(), fn (array $check) => ! $check['ok']);

        if ($failed !== []) {
            throw ValidationException::withMessages(['tag' => 'Fix the failed checks first: '.implode(', ', array_column($failed, 'label')).'.']);
        }

        $changed = array_column($this->localChanges(), 'path');

        $update = SystemUpdate::query()->create([
            'from_version' => $this->currentBuild(),
            'from_commit' => $this->headCommit(),
            'to_version' => $tag,
            'kept_files' => $keep === null ? $changed : array_values(array_intersect($changed, $keep)),
            'status' => SystemUpdate::PENDING,
            'started_by' => $actor->getKey(),
        ]);

        $this->audit->record('system.update_started', $actor, $update, [
            'from' => $update->from_version,
            'to' => $tag,
            'kept' => count($update->kept_files ?? []),
            'replaced' => count($changed) - count($update->kept_files ?? []),
        ]);

        $this->launch($update);

        return $update;
    }

    /**
     * Start `php artisan cms:update --run=ID` detached from this request.
     */
    protected function launch(SystemUpdate $update): void
    {
        $php = (new PhpExecutableFinder)->find(false) ?: 'php';

        Process::path(base_path())->run(sprintf(
            'nohup %s artisan cms:update --run=%d > /dev/null 2>&1 &',
            escapeshellarg($php),
            $update->getKey(),
        ));
    }

    /**
     * Do the update. Called by the cms:update command.
     */
    public function run(SystemUpdate $update): bool
    {
        $lock = Cache::lock(self::LOCK, 3600);

        if (! $lock->get()) {
            $this->finish($update, SystemUpdate::FAILED, 'Another update holds the lock.');

            return false;
        }

        $wasDown = Setting::getBooleanValue('features.maintenance_mode', false);
        $migrated = false;
        $changes = [];

        try {
            $update->forceFill(['status' => SystemUpdate::RUNNING, 'started_at' => now()])->save();
            $update->appendLog('Updating from '.($update->from_version ?? 'unknown').' to '.$update->to_version.'.');

            $this->setMaintenance(true);
            $update->appendLog('Maintenance mode on. Visitors see the maintenance page.');

            $changes = $this->localChanges();
            $this->saveChanges($update, $changes);

            $this->step($update, 'Fetching the release', $this->fetchCommand($update->to_version), env: $this->gitAuthEnv());
            // --force: local edits were saved above and are put back next.
            $this->step($update, 'Switching the code', [$this->gitBinary(), '-c', 'advice.detachedHead=false', 'checkout', '--force', '--quiet', 'tags/'.$update->to_version]);
            $this->keepChanges($update, $changes);
            $this->step($update, 'Installing PHP packages', $this->composerInstall(), 900);

            if ($this->buildsAssets()) {
                $npm = (string) $this->binary('npm', 'updates.npm_path');
                $this->step($update, 'Installing JavaScript packages', [$npm, 'ci', '--no-audit', '--no-fund'], 900);
                $this->step($update, 'Building the website assets', [$npm, 'run', 'build'], 900);
            }

            $this->step($update, 'Updating the database', $this->artisan('migrate', '--force'), 600);
            $migrated = true;

            $this->step($update, 'Clearing caches', $this->artisan('optimize:clear'));

            if (app()->isProduction()) {
                $this->step($update, 'Caching configuration', $this->artisan('optimize'));
            }

            Cache::forget(self::WAITING_CACHE);
            $this->finish($update, SystemUpdate::SUCCEEDED, 'Done. The website is on '.$update->to_version.'.');

            return true;
        } catch (\Throwable $e) {
            $update->appendLog('FAILED: '.$e->getMessage());
            $this->rollBack($update, $migrated, $changes);
            $this->finish($update, SystemUpdate::FAILED, 'The update did not finish. See the log above.');

            return false;
        } finally {
            $this->setMaintenance($wasDown);
            $lock->release();
            Cache::forget(self::RELEASE_CACHE);
        }
    }

    /**
     * Put the code back on the commit the update started from. Skipped
     * once the database is migrated: older code may not fit the new schema.
     */
    /**
     * @param  list<array{path: string, change: string}>  $changes
     */
    private function rollBack(SystemUpdate $update, bool $migrated, array $changes): void
    {
        if ($migrated || $update->from_commit === null) {
            $update->appendLog($migrated
                ? 'The database was already updated, so the code stays on '.$update->to_version.'. Fix the problem and run the update again.'
                : 'No starting commit was recorded, so nothing was rolled back.');

            return;
        }

        $update->appendLog('Going back to the previous code ('.substr($update->from_commit, 0, 12).').');

        try {
            $this->step($update, 'Restoring the previous code', [$this->gitBinary(), '-c', 'advice.detachedHead=false', 'checkout', '--force', '--quiet', $update->from_commit]);

            foreach ($changes as $change) {
                $this->restoreChange($update, $change);
            }

            if ($changes !== []) {
                $update->appendLog('Put back all '.count($changes).' of your changed files.');
            }

            $this->step($update, 'Restoring PHP packages', $this->composerInstall(), 900);
            $this->step($update, 'Clearing caches', $this->artisan('optimize:clear'));
        } catch (\Throwable $e) {
            $update->appendLog('Rolling back failed too: '.$e->getMessage().' Restore the site by hand.');
        }
    }

    /**
     * Fetches just the release tag from the update repository, so the
     * checkout's own remotes (a fork, a deploy mirror) do not matter.
     *
     * @return list<string>
     */
    private function fetchCommand(string $tag): array
    {
        return [
            $this->gitBinary(), 'fetch', '--force', '--no-tags',
            'https://github.com/'.$this->repository().'.git',
            "+refs/tags/{$tag}:refs/tags/{$tag}",
        ];
    }

    /**
     * The access token for a private repository, passed to git through its
     * environment so it never appears in the command line or the log.
     *
     * @return array<string, string>
     */
    private function gitAuthEnv(): array
    {
        $token = trim((string) Setting::getValue('updates.token', ''));

        if ($token === '') {
            return [];
        }

        return [
            'GIT_TERMINAL_PROMPT' => '0',
            'GIT_CONFIG_COUNT' => '1',
            'GIT_CONFIG_KEY_0' => 'http.https://github.com/.extraheader',
            'GIT_CONFIG_VALUE_0' => 'Authorization: Basic '.base64_encode('x-access-token:'.$token),
        ];
    }

    /**
     * @param  list<string>  $command
     * @param  array<string, string>  $env
     */
    private function step(SystemUpdate $update, string $label, array $command, int $timeout = 300, array $env = []): ProcessResult
    {
        $update->forceFill(['step' => $label])->save();
        $update->appendLog('→ '.$label);

        $result = Process::path($this->root())->timeout($timeout)->env([...$this->commandEnv(), ...$env])->run($command);
        $output = trim($result->output()."\n".$result->errorOutput());

        if ($output !== '') {
            $update->appendLog(mb_substr($output, -6000));
        }

        if (! $result->successful()) {
            throw new UpdateStepFailed($label.' failed (exit code '.$result->exitCode().').');
        }

        return $result;
    }

    /**
     * Environment for the update commands. An update started from the admin
     * runs without HOME (PHP-FPM clears the environment), and composer and
     * npm refuse to run without one, so they get a home inside storage. A
     * HOME or COMPOSER_HOME the server already sets is left alone, keeping
     * any global composer credentials.
     *
     * @return array<string, string>
     */
    public function commandEnv(): array
    {
        $env = ['COMPOSER_NO_INTERACTION' => '1'];

        if (trim((string) getenv('HOME')) === '') {
            $home = storage_path('app/private/updater-home');
            File::ensureDirectoryExists($home);
            $env['HOME'] = $home;

            if (trim((string) getenv('COMPOSER_HOME')) === '') {
                $env['COMPOSER_HOME'] = $home.'/composer';
            }
        }

        return $env;
    }

    private function finish(SystemUpdate $update, string $status, string $message): void
    {
        $update->appendLog($message);
        $update->forceFill(['status' => $status, 'step' => null, 'finished_at' => now()])->save();

        $this->audit->record('system.update_'.$status, $update->starter, $update, ['to' => $update->to_version]);
    }

    private function setMaintenance(bool $on): void
    {
        Setting::query()->updateOrCreate(
            ['key' => 'features.maintenance_mode'],
            ['value' => $on ? 'true' : 'false', 'type' => 'boolean', 'group' => 'features'],
        );
    }

    // ---------------------------------------------------------------------
    // Commands
    // ---------------------------------------------------------------------

    /**
     * @return list<string>
     */
    private function composerInstall(): array
    {
        $composer = (string) $this->composer();
        $command = str_ends_with($composer, '.phar') ? [$this->php(), $composer] : [$composer];

        return [...$command, 'install', '--no-interaction', '--prefer-dist', '--optimize-autoloader', ...(app()->isProduction() ? ['--no-dev'] : [])];
    }

    /**
     * @return list<string>
     */
    private function artisan(string ...$arguments): array
    {
        return [$this->php(), 'artisan', ...$arguments];
    }

    private function php(): string
    {
        return (new PhpExecutableFinder)->find(false) ?: 'php';
    }

    private function composer(): ?string
    {
        if (is_file(base_path('composer.phar'))) {
            return base_path('composer.phar');
        }

        return $this->binary('composer', 'updates.composer_path');
    }

    private function binary(string $name, string $setting): ?string
    {
        $configured = trim((string) Setting::getValue($setting, ''));

        if ($configured !== '') {
            return is_file($configured) && is_executable($configured) ? $configured : null;
        }

        return (new ExecutableFinder)->find($name, null, ['/usr/local/bin', '/usr/bin', '/opt/homebrew/bin']);
    }

    private function gitBinary(): string
    {
        return $this->binary('git', 'updates.git_path') ?? 'git';
    }

    /**
     * Run a read-only git command and return its trimmed output.
     *
     * @param  list<string>  $arguments
     */
    private function git(array $arguments): ?string
    {
        if (! function_exists('proc_open')) {
            return null;
        }

        try {
            $result = Process::path($this->root())->timeout(15)->run([$this->gitBinary(), ...$arguments]);
        } catch (\Throwable) {
            return null;
        }

        return $result->successful() ? trim($result->output()) : null;
    }

    /**
     * "3 files changed here (app/Models/User.php, routes/web.php, +1). ..."
     *
     * @param  list<array{path: string, change: string}>  $changes
     */
    private function localChangesDetail(array $changes): string
    {
        if ($changes === []) {
            return 'No files changed here since the installed release.';
        }

        $files = array_column($changes, 'path');
        $shown = array_slice($files, 0, 2);
        $more = count($files) - count($shown);

        return sprintf(
            '%d %s changed here (%s%s). You choose which to keep when you update; a copy of each is saved first.',
            count($files),
            count($files) === 1 ? 'file' : 'files',
            implode(', ', $shown),
            $more > 0 ? ", +{$more}" : '',
        );
    }

    /**
     * Clear the cached release so the next check asks GitHub again.
     */
    public function forgetRelease(): void
    {
        Cache::forget(self::RELEASE_CACHE);
        Cache::forget(self::WAITING_CACHE);
    }
}
