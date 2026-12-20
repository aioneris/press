<?php

namespace App\Livewire\Admin;

use App\Models\Setting;
use App\Models\SystemUpdate;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Updates\UpdateManager;
use Filament\Actions\Action;
use Filament\Actions\Concerns\InteractsWithActions;
use Filament\Actions\Contracts\HasActions;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Js;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Component;

/**
 * The Updates tab of Site Settings: super admins update the website to the
 * latest GitHub release. Its own Livewire component, so the live log can
 * refresh without re-rendering the settings form.
 *
 * @property-read Schema $form
 */
class UpdatesPanel extends Component implements HasActions, HasSchemas
{
    use InteractsWithActions;
    use InteractsWithSchemas;

    /** @var array<string, mixed> */
    public array $data = [];

    /** @var list<array{path: string, change: string, incoming: bool|null}>|null */
    private ?array $review = null;

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isSuperAdmin();
    }

    public function mount(): void
    {
        abort_unless(self::canAccess(), 403);

        $this->form->fill([
            'repository' => Setting::getValue('updates.repository', ''),
            'token' => '',
            'build_assets' => $this->updates()->buildsAssets(),
            'composer_path' => Setting::getValue('updates.composer_path', ''),
            'npm_path' => Setting::getValue('updates.npm_path', ''),
        ]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Section::make('Update source')
                    ->icon('heroicon-o-cog-6-tooth')
                    ->description('Where releases come from and how they are installed.')
                    ->compact()
                    ->collapsible()
                    ->collapsed()
                    ->columns(2)
                    ->schema([
                        TextInput::make('repository')
                            ->label('GitHub repository')
                            ->placeholder(UpdateManager::OFFICIAL_REPOSITORY)
                            ->helperText('Leave empty for official releases. Set it only for your own fork.')
                            ->regex('/^[A-Za-z0-9_.\-]+\/[A-Za-z0-9_.\-]+$/')
                            ->maxLength(140),
                        TextInput::make('token')
                            ->label('Access token')
                            ->password()
                            ->revealable()
                            ->placeholder(fn () => filled(Setting::getValue('updates.token')) ? 'Saved. Type to replace.' : 'Only for private repositories')
                            ->helperText('Read-only token. Stored encrypted.')
                            ->maxLength(255),
                        Toggle::make('build_assets')
                            ->label('Build the website assets (npm)')
                            ->helperText('Turn off if your releases ship public/build.')
                            ->live(),
                        TextInput::make('composer_path')
                            ->label('Composer path')
                            ->placeholder('Found automatically')
                            ->maxLength(255),
                        TextInput::make('npm_path')
                            ->label('npm path')
                            ->placeholder('Found automatically')
                            ->visible(fn (Get $get) => (bool) $get('build_assets'))
                            ->maxLength(255),
                    ])
                    ->footerActions([
                        Action::make('saveSource')->label('Save')->icon('heroicon-o-check')->size('sm')->action(fn () => $this->saveSource()),
                    ]),
            ]);
    }

    public function checkAction(): Action
    {
        return Action::make('check')
            ->label('Check again')
            ->icon('heroicon-o-arrow-path')
            ->color('gray')
            ->action(function (): void {
                $this->updates()->refreshWaiting(fresh: true);
                $release = $this->updates()->latestRelease();

                Notification::make()
                    ->title($release === null ? 'Could not read the latest release' : 'Latest release: '.$release['tag'])
                    ->{$release === null ? 'warning' : 'success'}()
                    ->send();
            });
    }

    public function updateAction(): Action
    {
        return Action::make('update')
            ->label(fn () => 'Update to '.($this->release()['tag'] ?? ''))
            ->icon('heroicon-o-arrow-up-circle')
            ->visible(fn () => $this->updateAvailable() && $this->activeUpdate() === null)
            ->modalHeading(fn () => 'Update to '.($this->release()['tag'] ?? '').'?')
            ->modalDescription('Back up your database first. Visitors will see a maintenance page for a few minutes.')
            ->modalIcon('heroicon-o-arrow-up-circle')
            ->modalWidth(fn () => $this->overwrites() === [] ? null : '3xl')
            // Keep the confirmation field and buttons in the same scrollable area.
            ->stickyModalFooter(false)
            ->extraModalWindowAttributes(['class' => 'cp-update-dialog'])
            ->schema([
                CheckboxList::make('keep')
                    ->label(fn () => 'Files to review ('.count($this->overwrites()).')')
                    ->aboveContent('Keep files checked to preserve your changes. Uncheck them to use the release version.')
                    ->helperText(function (): string {
                        $other = count($this->reviewChanges()) - count($this->overwrites());

                        return 'Files are backed up before the update.'.match (true) {
                            $other === 1 => ' One other file will stay unchanged.',
                            $other > 1 => " {$other} other files will stay unchanged.",
                            default => '',
                        };
                    })
                    ->options(fn () => collect($this->overwrites())->mapWithKeys(fn (array $file) => [$file['path'] => $file['path']])->all())
                    ->descriptions(fn () => collect($this->overwrites())->mapWithKeys(fn (array $file) => [$file['path'] => $this->describeChange($file, compact: true)])->all())
                    ->default(fn () => array_column($this->overwrites(), 'path'))
                    ->bulkToggleable()
                    ->searchable(fn () => count($this->overwrites()) > 8)
                    ->gridDirection('row')
                    ->extraAttributes(['class' => 'cp-update-files'])
                    ->visible(fn () => $this->overwrites() !== []),
                TextInput::make('confirm')
                    ->label(fn () => 'Type '.($this->release()['tag'] ?? '').' to confirm')
                    ->suffixAction(
                        Action::make('copyVersion')
                            ->iconButton()
                            ->tooltip('Copy version')
                            ->label(fn () => 'Copy '.($this->release()['tag'] ?? ''))
                            ->icon(Heroicon::ClipboardDocument)
                            ->color('gray')
                            ->alpineClickHandler(fn () => 'window.navigator.clipboard.writeText('.Js::from($this->release()['tag'] ?? '').')'
                                ."\n\$tooltip('Copied', { theme: \$store.theme, timeout: 2000 })"),
                    )
                    ->required()
                    ->in(fn () => [$this->release()['tag'] ?? '']),
            ])
            ->modalSubmitActionLabel('Start the update')
            ->action(fn (array $data) => $this->startUpdate($this->keptFiles((array) ($data['keep'] ?? []))));
    }

    /**
     * Ticked files, plus every changed file the update does not touch (it
     * is not listed, so it is always kept). Null when nothing changed here.
     *
     * @param  array<int|string, mixed>  $ticked
     * @return list<string>|null
     */
    public function keptFiles(array $ticked): ?array
    {
        if ($this->reviewChanges() === []) {
            return null;
        }

        $listed = array_flip(array_column($this->overwrites(), 'path'));
        $untouched = array_column(array_filter($this->reviewChanges(), fn (array $file) => ! isset($listed[$file['path']])), 'path');
        $ticked = array_values(array_filter(array_map('strval', $ticked), fn (string $path) => isset($listed[$path])));

        return array_values(array_unique([...$ticked, ...$untouched]));
    }

    /**
     * @param  list<string>|null  $keep  Changed files to keep; null keeps them all.
     */
    public function startUpdate(?array $keep = null): void
    {
        abort_unless(self::canAccess(), 403);

        $user = Auth::user();
        assert($user instanceof User);

        try {
            $this->updates()->start($user, (string) ($this->release()['tag'] ?? ''), $keep);
        } catch (ValidationException $e) {
            Notification::make()->title('The update did not start')->body(collect($e->errors())->flatten()->first())->danger()->send();

            return;
        }

        Notification::make()->title('Update started')->body('This page follows its progress.')->success()->send();
    }

    public function saveSource(): void
    {
        abort_unless(self::canAccess(), 403);

        $state = $this->form->getState();
        $before = Setting::getValue('updates.repository', '');

        foreach (['repository' => 'updates.repository', 'composer_path' => 'updates.composer_path', 'npm_path' => 'updates.npm_path'] as $field => $key) {
            Setting::query()->updateOrCreate(['key' => $key], ['value' => trim((string) ($state[$field] ?? '')), 'type' => 'string', 'group' => 'updates']);
        }

        Setting::query()->updateOrCreate(['key' => 'updates.build_assets'], ['value' => ($state['build_assets'] ?? true) ? 'true' : 'false', 'type' => 'boolean', 'group' => 'updates']);

        if (filled($state['token'] ?? null)) {
            Setting::query()->updateOrCreate(['key' => 'updates.token'], ['value' => trim((string) $state['token']), 'type' => 'string', 'group' => 'updates']);
            $this->data['token'] = '';
        }

        $this->updates()->forgetRelease();

        app(AuditLogger::class)->record('system.update_source_changed', Auth::user(), null, [
            'repository' => trim((string) ($state['repository'] ?? '')),
            'previous_repository' => $before,
            'replaced_credentials' => filled($state['token'] ?? null),
        ]);

        Notification::make()->title('Update source saved')->success()->send();
    }

    // ---------------------------------------------------------------------
    // View data
    // ---------------------------------------------------------------------

    /**
     * @return array{tag: string, name: string, notes: string, url: string, published_at: string|null}|null
     */
    public function release(): ?array
    {
        return $this->updates()->latestRelease();
    }

    /**
     * Files changed on this site, flagged with whether the waiting release
     * changes them too.
     *
     * @return list<array{path: string, change: string, incoming: bool|null}>
     */
    public function reviewChanges(): array
    {
        if ($this->review !== null) {
            return $this->review;
        }

        $tag = $this->release()['tag'] ?? null;

        return $this->review = $tag !== null && $this->updateAvailable()
            ? $this->updates()->reviewChanges($tag)
            : array_map(fn (array $change) => $change + ['incoming' => null], $this->updates()->localChanges());
    }

    /**
     * The changed files the update would overwrite: those the release
     * changes too, and those it cannot tell about (GitHub unreachable).
     *
     * @return list<array{path: string, change: string, incoming: bool|null}>
     */
    public function overwrites(): array
    {
        return array_values(array_filter($this->reviewChanges(), fn (array $file) => $file['incoming'] !== false));
    }

    /**
     * @param  array{path: string, change: string, incoming: bool|null}  $file
     */
    public function describeChange(array $file, bool $compact = false): HtmlString
    {
        $what = match ($file['change']) {
            'added' => 'Added on this site',
            'deleted' => 'Deleted on this site',
            default => 'Edited on this site',
        };

        if ($compact) {
            return new HtmlString($what.' · '.($file['incoming'] ? 'Also changed in this release' : 'Release changes unknown'));
        }

        $incoming = match ($file['incoming']) {
            true => '<span class="font-medium text-amber-600 dark:text-amber-400">The update changes this file too: keeping yours skips those changes.</span>',
            false => 'The update does not touch it.',
            null => 'Could not check whether the update changes it.',
        };

        return new HtmlString(e($what).' · '.$incoming);
    }

    public function updateAvailable(): bool
    {
        return $this->updates()->refreshWaiting();
    }

    public function releaseNotes(): ?HtmlString
    {
        $notes = trim($this->release()['notes'] ?? '');

        return $notes === '' ? null : new HtmlString(Str::markdown($notes, ['html_input' => 'strip', 'allow_unsafe_links' => false]));
    }

    public function activeUpdate(): ?SystemUpdate
    {
        return SystemUpdate::query()->whereIn('status', [SystemUpdate::PENDING, SystemUpdate::RUNNING])->latest('id')->first();
    }

    /**
     * @return Collection<int, SystemUpdate>
     */
    public function history(): Collection
    {
        return SystemUpdate::query()->with('starter')->latest('id')->limit(10)->get();
    }

    /**
     * @return list<array{label: string, ok: bool, detail: string}>
     */
    public function checks(): array
    {
        return $this->updates()->preflight();
    }

    public function updates(): UpdateManager
    {
        return app(UpdateManager::class);
    }

    /**
     * Shown while the panel loads, so Site Settings never waits on GitHub.
     */
    public function placeholder(): string
    {
        return '<div class="cp-updates"><p class="text-sm text-gray-500 dark:text-gray-400">Checking for updates…</p></div>';
    }

    public function render(): View
    {
        return view('filament.settings.updates');
    }
}
