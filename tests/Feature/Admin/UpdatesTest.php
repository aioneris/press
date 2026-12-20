<?php

use App\Filament\Pages\SiteSettings;
use App\Livewire\Admin\UpdatesPanel;
use App\Models\Setting;
use App\Models\SystemUpdate;
use App\Services\Updates\UpdateManager;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->admin = cmsUser('admin');

    foreach (['updates.repository' => 'acme/press-by-c', 'updates.composer_path' => PHP_BINARY, 'updates.build_assets' => 'false'] as $key => $value) {
        Setting::query()->updateOrCreate(['key' => $key], ['value' => $value, 'type' => 'string', 'group' => 'updates']);
    }

    Http::fake(['api.github.com/repos/acme/press-by-c/releases/latest' => Http::response([
        'tag_name' => 'v2.0.0',
        'name' => 'Version 2',
        'body' => "## New\n- Faster pages\n<script>alert(1)</script>",
        'html_url' => 'https://github.com/acme/press-by-c/releases/tag/v2.0.0',
        'published_at' => now()->subDay()->toIso8601String(),
    ])]);
});

/**
 * Fake every command. $results maps a piece of the command line to
 * [exit code, output], or to a closure that does something (like a
 * checkout writing files) and returns one; anything else succeeds with no
 * output.
 *
 * @param  array<string, array{0: int, 1?: string}|Closure>  $results
 */
function fakeCommands(array $results = []): void
{
    $defaults = [
        'describe --tags --abbrev=0' => [0, 'v1.4.0'],
        'describe --tags --always' => [0, 'v1.4.0'],
        'rev-parse --is-inside-work-tree' => [0, 'true'],
        'rev-parse HEAD' => [0, 'abc123def456'],
        'status --porcelain' => [0, ''],
    ];

    $GLOBALS['updates_test_ran'] = [];

    Process::fake(function (PendingProcess $process) use ($results, $defaults) {
        $line = is_array($process->command) ? implode(' ', $process->command) : $process->command;
        $GLOBALS['updates_test_ran'][] = $line;

        foreach ([...$defaults, ...$results] as $needle => $result) {
            if (str_contains($line, $needle)) {
                $result = $result instanceof Closure ? $result() : $result;

                return Process::result($result[1] ?? '', exitCode: $result[0]);
            }
        }

        return Process::result('');
    });
}

/**
 * @return list<string>
 */
function ranCommands(): array
{
    return $GLOBALS['updates_test_ran'] ?? [];
}

test('super admins see the updates tab in site settings', function () {
    fakeCommands();

    $this->actingAs($this->admin)->get(SiteSettings::getUrl())
        ->assertOk()
        ->assertSee('Checking for updates');

    // The panel loads after the page, so GitHub never holds Site Settings up.
    Livewire::test(UpdatesPanel::class)
        ->assertSee('Pre-flight checks')
        ->assertSee('v2.0.0')
        ->assertSee('Update available');
});

test('site settings still opens when github cannot be reached', function () {
    fakeCommands();
    Http::fake(['api.github.com/*' => fn () => throw new ConnectionException('Connection timed out')]);
    $this->actingAs($this->admin);

    $this->get(SiteSettings::getUrl())->assertOk();

    expect(app(UpdateManager::class)->latestRelease(fresh: true))->toBeNull();
    Livewire::test(UpdatesPanel::class)->assertOk()->assertSee('Pre-flight checks');
});

test('other administrators get no updates tab and cannot load the panel', function () {
    $administrator = cmsUser('administrator');
    $this->actingAs($administrator);

    if (SiteSettings::canAccess()) {
        $this->get(SiteSettings::getUrl())->assertOk()->assertDontSee('Pre-flight checks');
    }

    Livewire::test(UpdatesPanel::class)->assertForbidden();
});

test('the old updates address is gone', function () {
    $this->actingAs($this->admin)->get('/admin/updates')->assertNotFound();
});

test('release notes are shown without raw html', function () {
    fakeCommands();
    $this->actingAs($this->admin);

    $notes = (string) Livewire::test(UpdatesPanel::class)->instance()->releaseNotes();

    expect($notes)->toContain('<li>Faster pages</li>')->not->toContain('<script>');
});

test('the release is not found when github does not answer', function () {
    Setting::query()->where('key', 'updates.repository')->sole()->update(['value' => 'acme/missing']);
    Http::fake(['api.github.com/repos/acme/missing/*' => Http::response([], 404)]);
    fakeCommands();

    expect(app(UpdateManager::class)->latestRelease(fresh: true))->toBeNull();
});

test('starting an update records it and launches the updater in the background', function () {
    fakeCommands();

    $update = app(UpdateManager::class)->start($this->admin, 'v2.0.0');

    expect($update->status)->toBe(SystemUpdate::PENDING)
        ->and($update->from_commit)->toBe('abc123def456')
        ->and($update->to_version)->toBe('v2.0.0');

    expect(collect(ranCommands())->contains(fn ($line) => str_contains($line, 'nohup') && str_contains($line, 'cms:update --run='.$update->id)))->toBeTrue();
});

test('updates need a super admin, the latest release and passing checks', function () {
    fakeCommands();
    $updates = app(UpdateManager::class);

    expect(fn () => $updates->start(cmsUser('administrator'), 'v2.0.0'))->toThrow(AuthorizationException::class)
        ->and(fn () => $updates->start($this->admin, 'v9.9.9'))->toThrow(ValidationException::class);

    fakeCommands(['describe --tags --abbrev=0' => [0, 'v2.0.0']]);
    expect(fn () => $updates->start($this->admin, 'v2.0.0'))->toThrow(ValidationException::class, 'already installed');

    expect(SystemUpdate::query()->count())->toBe(0);
});

test('a successful update checks out the release, migrates and leaves maintenance mode as it was', function () {
    fakeCommands();
    $update = SystemUpdate::query()->create(['from_version' => 'v1.4.0', 'from_commit' => 'abc123', 'to_version' => 'v2.0.0', 'status' => SystemUpdate::PENDING]);

    expect(app(UpdateManager::class)->run($update))->toBeTrue();

    $update->refresh();
    $ran = ranCommands();

    expect($update->status)->toBe(SystemUpdate::SUCCEEDED)
        ->and($update->finished_at)->not->toBeNull()
        ->and($update->log)->toContain('Updating the database')
        ->and(collect($ran)->contains(fn ($l) => str_contains($l, 'checkout --force --quiet tags/v2.0.0')))->toBeTrue()
        ->and(collect($ran)->contains(fn ($l) => str_contains($l, 'install --no-interaction')))->toBeTrue()
        ->and(collect($ran)->contains(fn ($l) => str_contains($l, 'migrate --force')))->toBeTrue()
        ->and(Setting::getBooleanValue('features.maintenance_mode'))->toBeFalse();
});

test('composer gets a home when the update runs without one, as it does when started from the admin', function () {
    $env = null;
    Process::fake(function (PendingProcess $process) use (&$env) {
        $line = is_array($process->command) ? implode(' ', $process->command) : $process->command;

        if (str_contains($line, 'install --no-interaction')) {
            $env = $process->environment;
        }

        return Process::result(str_contains($line, 'describe --tags') ? 'v1.4.0' : '');
    });
    $home = getenv('HOME');
    $composerHome = getenv('COMPOSER_HOME');
    putenv('HOME');
    putenv('COMPOSER_HOME');

    try {
        $update = SystemUpdate::query()->create(['from_version' => 'v1.4.0', 'from_commit' => 'abc123', 'to_version' => 'v2.0.0', 'status' => SystemUpdate::PENDING]);
        expect(app(UpdateManager::class)->run($update))->toBeTrue();
    } finally {
        $home === false ? putenv('HOME') : putenv("HOME={$home}");
        $composerHome === false ? putenv('COMPOSER_HOME') : putenv("COMPOSER_HOME={$composerHome}");
    }

    expect($env['HOME'] ?? null)->toBe(storage_path('app/private/updater-home'))
        ->and($env['COMPOSER_HOME'] ?? null)->toBe(storage_path('app/private/updater-home/composer'))
        ->and(is_dir(storage_path('app/private/updater-home')))->toBeTrue();
});

test('a home the server already sets is kept for composer', function () {
    $home = getenv('HOME');
    putenv('HOME=/home/site');

    try {
        expect(app(UpdateManager::class)->commandEnv())->not->toHaveKey('HOME')->not->toHaveKey('COMPOSER_HOME');
    } finally {
        $home === false ? putenv('HOME') : putenv("HOME={$home}");
    }
});

test('a failure before migrating puts the previous code back', function () {
    fakeCommands(['install --no-interaction' => [1, 'Your requirements could not be resolved']]);
    $update = SystemUpdate::query()->create(['from_version' => 'v1.4.0', 'from_commit' => 'abc123', 'to_version' => 'v2.0.0', 'status' => SystemUpdate::PENDING]);

    expect(app(UpdateManager::class)->run($update))->toBeFalse();

    $update->refresh();

    expect($update->status)->toBe(SystemUpdate::FAILED)
        ->and($update->log)->toContain('Your requirements could not be resolved')
        ->and($update->log)->toContain('Going back to the previous code')
        ->and(collect(ranCommands())->contains(fn ($l) => str_contains($l, 'checkout --force --quiet abc123')))->toBeTrue()
        ->and(collect(ranCommands())->contains(fn ($l) => str_contains($l, 'migrate')))->toBeFalse()
        ->and(Setting::getBooleanValue('features.maintenance_mode'))->toBeFalse();
});

test('a failure after migrating keeps the new code', function () {
    fakeCommands(['optimize:clear' => [1, 'boom']]);
    $update = SystemUpdate::query()->create(['from_version' => 'v1.4.0', 'from_commit' => 'abc123', 'to_version' => 'v2.0.0', 'status' => SystemUpdate::PENDING]);

    app(UpdateManager::class)->run($update);

    expect($update->refresh()->status)->toBe(SystemUpdate::FAILED)
        ->and($update->log)->toContain('The database was already updated')
        ->and(collect(ranCommands())->contains(fn ($l) => str_contains($l, 'checkout --force --quiet abc123')))->toBeFalse();
});

test('an update started from the page needs the version typed', function () {
    fakeCommands();
    $this->actingAs($this->admin);

    Livewire::test(UpdatesPanel::class)
        ->callAction('update', ['confirm' => 'v1.0.0'])
        ->assertHasActionErrors(['confirm']);

    Livewire::test(UpdatesPanel::class)->callAction('update', ['confirm' => 'v2.0.0'])->assertHasNoActionErrors();

    expect(SystemUpdate::query()->sole()->to_version)->toBe('v2.0.0');
});

test('the command line can check for a release', function () {
    fakeCommands();

    $this->artisan('cms:update --check')->expectsOutputToContain('v2.0.0')->assertSuccessful();
});

test('official releases are used unless a fork is set', function () {
    Setting::query()->where('key', 'updates.repository')->sole()->update(['value' => '']);

    expect(app(UpdateManager::class)->repository())->toBe('aioneris/press');
});

test('the release is fetched from the update repository, with the token kept out of the command', function () {
    setSetting('updates.token', 'ghp_secret123');
    fakeCommands();
    $env = [];
    Process::fake(function (PendingProcess $process) use (&$env) {
        $line = implode(' ', (array) $process->command);
        $GLOBALS['updates_test_ran'][] = $line;

        if (str_contains($line, ' fetch ')) {
            $env = $process->environment;
        }

        return Process::result(str_contains($line, 'describe') ? 'v1.4.0' : '');
    });

    $update = SystemUpdate::query()->create(['from_version' => 'v1.4.0', 'from_commit' => 'abc123', 'to_version' => 'v2.0.0', 'status' => SystemUpdate::PENDING]);
    app(UpdateManager::class)->run($update);

    $fetch = collect(ranCommands())->first(fn (string $line) => str_contains($line, ' fetch '));

    expect($fetch)->toContain('https://github.com/acme/press-by-c.git +refs/tags/v2.0.0:refs/tags/v2.0.0')
        ->and($fetch)->not->toContain('origin')
        ->and($fetch)->not->toContain('ghp_secret123')
        ->and($env['GIT_CONFIG_VALUE_0'] ?? '')->toBe('Authorization: Basic '.base64_encode('x-access-token:ghp_secret123'))
        ->and($update->refresh()->log)->not->toContain('ghp_secret123');
});

test('the update button only shows when a newer release is out', function () {
    fakeCommands();
    $this->actingAs($this->admin);

    Livewire::test(UpdatesPanel::class)->assertActionVisible('update');

    fakeCommands(['describe --tags --abbrev=0' => [0, 'v2.0.0']]);
    Livewire::test(UpdatesPanel::class)->assertActionHidden('update')->assertDontSee('Update to');
});

test('a waiting update is remembered for the menu badge without calling github again', function () {
    fakeCommands();
    $updates = app(UpdateManager::class);

    expect($updates->updateWaiting())->toBeFalse()
        ->and($updates->refreshWaiting())->toBeTrue()
        ->and($updates->updateWaiting())->toBeTrue();

    expect(SiteSettings::getNavigationBadge())->toBeNull();

    $this->actingAs($this->admin);
    expect(SiteSettings::getNavigationBadge())->toBe('Update')
        ->and(SiteSettings::getNavigationBadgeColor())->toBe('danger');

    $this->actingAs(cmsUser('administrator'));
    expect(SiteSettings::getNavigationBadge())->toBeNull();
});

test('the updates tab is flagged and the status card glows when an update is waiting', function () {
    fakeCommands();
    $this->actingAs($this->admin);

    // Loading the panel (or the hourly check) records what it found.
    Livewire::test(UpdatesPanel::class)->assertSeeHtml('data-glow');

    $this->get(SiteSettings::getUrl())->assertOk()->assertSee('New');

    fakeCommands(['describe --tags --abbrev=0' => [0, 'v2.0.0']]);
    Livewire::test(UpdatesPanel::class)->assertDontSeeHtml('data-glow');

    expect(app(UpdateManager::class)->updateWaiting())->toBeFalse();
});

test('the hourly check keeps the waiting flag current', function () {
    fakeCommands();

    $this->artisan('cms:update --check')->assertSuccessful();

    expect(app(UpdateManager::class)->updateWaiting())->toBeTrue();
});

test('local changes are listed instead of blocking an update', function () {
    fakeCommands([
        'diff --name-status' => [0, "M\tapp/Models/User.php\nM\troutes/web.php\nD\tconfig/old.php"],
        'ls-files --others' => [0, 'app/Blocks/Types/MyBlock.php'],
    ]);

    $updates = app(UpdateManager::class);
    $check = collect($updates->preflight())->firstWhere('label', 'Your changes');

    expect($check['ok'])->toBeTrue()
        ->and($check['detail'])->toStartWith('4 files changed here (app/Blocks/Types/MyBlock.php, app/Models/User.php, +2).')
        ->and($updates->localChanges())->toBe([
            ['path' => 'app/Blocks/Types/MyBlock.php', 'change' => 'added'],
            ['path' => 'app/Models/User.php', 'change' => 'modified'],
            ['path' => 'config/old.php', 'change' => 'deleted'],
            ['path' => 'routes/web.php', 'change' => 'modified'],
        ]);

    $update = $updates->start($this->admin, 'v2.0.0', ['routes/web.php', 'not/a/change.php']);

    expect($update->kept_files)->toBe(['routes/web.php']);
});

test('paths outside the code folder are never listed', function () {
    fakeCommands([
        'diff --name-status' => [0, "M\t../outside.php\nM\t/etc/passwd\nM\tapp/ok.php"],
        'ls-files --others' => [0, '../../secret'],
    ]);

    expect(array_column(app(UpdateManager::class)->localChanges(), 'path'))->toBe(['app/ok.php']);
});

test('the review flags files the release changes too', function () {
    fakeCommands([
        'diff --name-status' => [0, "M\tapp/Theme.php\nM\tapp/Custom.php"],
    ]);
    Http::fake([
        'api.github.com/repos/acme/press-by-c/releases/latest' => Http::response(['tag_name' => 'v2.0.0', 'name' => 'v2', 'body' => '', 'html_url' => 'x', 'published_at' => null]),
        'api.github.com/repos/acme/press-by-c/compare/v1.4.0...v2.0.0' => Http::response(['files' => [
            ['filename' => 'app/Theme.php', 'status' => 'modified'],
            ['filename' => 'app/Renamed.php', 'previous_filename' => 'app/Old.php', 'status' => 'renamed'],
        ]]),
    ]);

    expect(app(UpdateManager::class)->reviewChanges('v2.0.0'))->toBe([
        ['path' => 'app/Custom.php', 'change' => 'modified', 'incoming' => false],
        ['path' => 'app/Theme.php', 'change' => 'modified', 'incoming' => true],
    ]);
});

test('when github lists too many files, whether the release changes a file is unknown', function () {
    fakeCommands(['diff --name-status' => [0, "M\tapp/Theme.php"]]);
    Http::fake([
        'api.github.com/repos/acme/press-by-c/compare/*' => Http::response(['files' => array_fill(0, 300, ['filename' => 'x.php'])]),
    ]);

    expect(app(UpdateManager::class)->reviewChanges('v2.0.0')[0]['incoming'])->toBeNull();
});

test('the update dialog lists only the changed files the update would overwrite, ticked, and keeps the rest', function () {
    fakeCommands(['diff --name-status' => [0, "M\tapp/Theme.php\nM\tapp/Custom.php\nM\tapp/Layout.php"]]);
    Http::fake([
        'api.github.com/repos/acme/press-by-c/releases/latest' => Http::response(['tag_name' => 'v2.0.0', 'name' => 'v2', 'body' => '', 'html_url' => 'x', 'published_at' => null]),
        'api.github.com/repos/acme/press-by-c/compare/*' => Http::response(['files' => [['filename' => 'app/Theme.php'], ['filename' => 'app/Layout.php']]]),
    ]);
    $this->actingAs($this->admin);

    Livewire::test(UpdatesPanel::class)
        ->assertSee('Your changes (3)')
        ->mountAction('update')
        ->assertActionDataSet(['keep' => ['app/Layout.php', 'app/Theme.php']])
        ->assertSee('keeping yours skips those changes')
        ->tap(function ($panel) {
            $html = $panel->instance()->mountedActionSchema0->toHtml();
            expect($html)->toContain('Also changed in this release', 'One other file will stay unchanged.', 'cp-update-files');
        })
        // A copy button next to the confirm box copies the version to paste in.
        ->assertActionVisible(TestAction::make('copyVersion')->schemaComponent('confirm', 'mountedActionSchema0'))
        ->assertActionHasLabel(TestAction::make('copyVersion')->schemaComponent('confirm', 'mountedActionSchema0'), 'Copy v2.0.0')
        ->tap(fn ($panel) => expect(array_column($panel->instance()->overwrites(), 'path'))->toBe(['app/Layout.php', 'app/Theme.php']))
        // Untick Theme.php: it takes the release; Custom.php is not listed and is kept.
        ->setActionData(['keep' => ['app/Layout.php'], 'confirm' => 'v2.0.0'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(SystemUpdate::query()->sole()->kept_files)->toBe(['app/Custom.php', 'app/Layout.php']);
});

describe('with real files', function () {
    beforeEach(function () {
        $this->root = sys_get_temp_dir().'/press-update-'.Str::random(8);
        config(['cms.updates.path' => $this->root]);

        foreach ([
            'app/Custom.php' => 'mine', // edited here, kept
            'app/Theme.php' => 'mine', // edited here, replaced by the release
            'app/New.php' => 'mine', // added here, kept
            'app/Extra.php' => 'mine', // added here, removed
        ] as $path => $contents) {
            File::ensureDirectoryExists(dirname($this->root.'/'.$path));
            File::put($this->root.'/'.$path, $contents);
        }
        // config/old.php was deleted here; kept deleted.

        $this->checkout = fn (string $contents) => function () use ($contents) {
            foreach (['app/Custom.php', 'app/Theme.php', 'config/old.php'] as $path) {
                File::ensureDirectoryExists(dirname($this->root.'/'.$path));
                File::put($this->root.'/'.$path, $contents);
            }

            return [0, ''];
        };

        $this->changes = [
            'diff --name-status' => [0, "M\tapp/Custom.php\nM\tapp/Theme.php\nD\tconfig/old.php"],
            'ls-files --others' => [0, "app/New.php\napp/Extra.php"],
            'ls-files --error-unmatch' => [1, ''],
        ];

        $this->update = SystemUpdate::query()->create([
            'from_version' => 'v1.4.0', 'from_commit' => 'abc123', 'to_version' => 'v2.0.0', 'status' => SystemUpdate::PENDING,
            'kept_files' => ['app/Custom.php', 'app/New.php', 'config/old.php'],
        ]);
    });

    afterEach(fn () => File::deleteDirectory($this->root));

    test('kept files keep their local version and the rest take the release', function () {
        fakeCommands([...$this->changes, 'checkout --force --quiet tags/v2.0.0' => ($this->checkout)('release')]);

        expect(app(UpdateManager::class)->run($this->update))->toBeTrue();

        $backup = $this->root.'/storage/app/private/updates/'.$this->update->id;

        expect(File::get($this->root.'/app/Custom.php'))->toBe('mine')
            ->and(File::get($this->root.'/app/Theme.php'))->toBe('release')
            ->and(File::get($this->root.'/app/New.php'))->toBe('mine')
            ->and(File::exists($this->root.'/app/Extra.php'))->toBeFalse()
            ->and(File::exists($this->root.'/config/old.php'))->toBeFalse()
            ->and(File::get($backup.'/files/app/Theme.php'))->toBe('mine')
            ->and(File::get($backup.'/files/app/Extra.php'))->toBe('mine')
            ->and($this->update->refresh()->log)->toContain('Kept your version of 3 files')
            ->and($this->update->log)->toContain('Took the release version of 2 files');
    });

    test('a failed update puts every local change back', function () {
        fakeCommands([
            ...$this->changes,
            'checkout --force --quiet tags/v2.0.0' => ($this->checkout)('release'),
            'checkout --force --quiet abc123' => ($this->checkout)('base'),
            'install --no-interaction' => [1, 'Your requirements could not be resolved'],
        ]);

        expect(app(UpdateManager::class)->run($this->update))->toBeFalse();

        foreach (['app/Custom.php', 'app/Theme.php', 'app/New.php', 'app/Extra.php'] as $path) {
            expect(File::get($this->root.'/'.$path))->toBe('mine');
        }

        expect(File::exists($this->root.'/config/old.php'))->toBeFalse()
            ->and($this->update->refresh()->log)->toContain('Put back all 5 of your changed files');
    });
});
