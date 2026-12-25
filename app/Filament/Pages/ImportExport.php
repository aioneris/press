<?php

namespace App\Filament\Pages;

use App\Http\Middleware\LimitTemporaryUploads;
use App\Jobs\ExportWebsite;
use App\Models\ContentCollection;
use App\Models\Page as ContentPage;
use App\Models\Post;
use App\Models\Setting;
use App\Models\User;
use App\Models\VersionedModel;
use App\Services\Operations\HealthChecks;
use App\Services\Portability\ImportException;
use App\Services\Portability\PlanTransfer;
use App\Services\Portability\SiteImporter;
use App\Support\Features;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Components\ToggleButtons;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\JsContent;
use Filament\Schemas\Schema;
use Filament\Support\Enums\GridDirection;
use Filament\Support\Enums\Width;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Website exports and imports, for super admins. Starter templates are
 * installed from Design › Website type.
 *
 * @property-read Schema $form
 */
class ImportExport extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?int $navigationSort = 50;

    protected static ?string $slug = 'import-export';

    protected static ?string $title = 'Import and export';

    protected static ?string $navigationLabel = 'Import and export';

    protected string $view = 'filament.pages.import-export';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    /** @var array<string, mixed>|null The last check or import: set only here, never by the browser. */
    #[Locked]
    public ?array $report = null;

    public static function getNavigationGroup(): ?string
    {
        return __('message.system_group');
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && Gate::forUser($user)->allows('modify', Setting::class);
    }

    public function mount(): void
    {
        $this->form->fill(['conflicts' => SiteImporter::OVERWRITE, 'design' => false, 'custom_css' => false, 'settings' => false, 'pricing' => false]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                FileUpload::make('file')
                    ->label('Export file')
                    ->hiddenLabel()
                    ->placeholder('Drop an export (.zip) here, or <span class="filepond--label-action">choose a file</span>')
                    ->acceptedFileTypes(['application/zip', 'application/x-zip-compressed', 'application/octet-stream'])
                    ->maxSize(LimitTemporaryUploads::IMPORT_MAX_KB)
                    ->storeFiles(false)
                    ->live()
                    ->afterStateUpdated(fn () => $this->report = null)
                    ->required(),
                Radio::make('conflicts')
                    ->label('If a page or post with the same address is already here')
                    ->options([
                        SiteImporter::OVERWRITE => 'Replace mine',
                        SiteImporter::RENAME => 'Keep both',
                        SiteImporter::SKIP => 'Keep mine',
                    ])
                    ->descriptions([
                        SiteImporter::OVERWRITE => 'The old version stays in its history.',
                        SiteImporter::RENAME => 'The new one becomes about-2.',
                        SiteImporter::SKIP => 'The new one is left out.',
                    ])
                    ->columns(['default' => 1, 'md' => 3])
                    ->gridDirection(GridDirection::Row)
                    ->extraAttributes(['class' => 'cp-choice-cards'])
                    ->live()
                    ->afterStateUpdated(fn () => $this->report = null)
                    ->required(),
                Group::make([
                    $this->replaceToggle('design', 'Replace the design', 'Theme, header, footer and menus. The current design stays in Design history.'),
                    $this->replaceToggle('custom_css', 'Replace custom CSS', 'The website’s custom CSS. Off: yours is kept. The admin’s custom CSS is never replaced.')
                        ->visible(fn (Get $get) => (bool) $get('design')),
                    $this->replaceToggle('settings', 'Replace public settings', 'Site name, language, homepage, modules and the privacy banner.'),
                    $this->replaceToggle('pricing', 'Update plans and prices', 'Plans with the same slug are updated and new ones are added. None is removed, and subscriptions people already have do not change.')
                        ->visible(fn () => PlanTransfer::allowed($this->user())),
                ])->extraAttributes(['class' => 'cp-transfer-switches']),
            ]);
    }

    private function replaceToggle(string $name, string $label, string $description): Toggle
    {
        return Toggle::make($name)
            ->label($label)
            ->hintIcon('heroicon-m-question-mark-circle', $description)
            ->hintColor('gray')
            ->live()
            ->afterStateUpdated(fn () => $this->report = null);
    }

    // ---------------------------------------------------------------------
    // Export
    // ---------------------------------------------------------------------

    public function exportAction(): Action
    {
        return Action::make('export')
            ->label('Create export')
            ->icon('heroicon-m-archive-box-arrow-down')
            ->modalHeading('Create an export')
            ->modalWidth(Width::FiveExtraLarge)
            // Stays where it is while what is chosen makes it longer or shorter.
            ->extraModalWindowAttributes(['class' => 'cp-export-dialog'])
            ->stickyModalHeader()
            ->stickyModalFooter()
            ->modalDescription('Never has accounts, passwords, API keys, payments, form submissions, subscribers or members’ records.')
            ->modalSubmitActionLabel('Create export')
            // What shows is decided in the browser, so nothing waits for the server.
            ->schema([
                ToggleButtons::make('what')
                    ->hiddenLabel()
                    ->options(['site' => 'The whole website', 'chosen' => 'Only what I choose'])
                    ->icons(['site' => 'heroicon-o-globe-alt', 'chosen' => 'heroicon-o-queue-list'])
                    ->helperText(JsContent::make(<<<'JS'
                        $get('what') === 'chosen' ? 'For updating another copy of this website, such as the live one.' : 'All content, the design and public settings, without plans and prices.'
                        JS))
                    ->default('site')
                    ->inline()
                    ->required(),
                CheckboxList::make('parts')
                    ->label('What to include')
                    ->options(fn () => array_filter([
                        'pages' => 'Pages', 'posts' => 'Posts',
                        'collections' => Features::module('collections') ? 'Collections' : null,
                        'design' => 'Design', 'settings' => 'Public settings',
                        'pricing' => self::plansToExport() ? 'Plans and prices' : null,
                    ]))
                    ->descriptions([
                        'pages' => 'Choose which below',
                        'posts' => 'Choose which below',
                        'collections' => 'Choose which below, with their entries',
                        'design' => 'Theme, header, footer, menus, custom CSS',
                        'settings' => 'Name, language, homepage, modules, privacy',
                        'pricing' => 'No subscribers or payments',
                    ])
                    ->default(['pages'])
                    ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
                    ->gridDirection(GridDirection::Row)
                    ->markAsRequired()
                    ->required(fn (Get $get) => $get('what') === 'chosen')
                    ->validationMessages(['required' => 'Choose at least one.'])
                    ->visibleJs("\$get('what') === 'chosen'"),
                $this->itemsField('pages', 'Which pages', ContentPage::class),
                $this->itemsField('posts', 'Which posts', Post::class),
                $this->onlyWith('collections', CheckboxList::make('collections')
                    ->label('Which collections')
                    ->options(fn () => Features::module('collections') ? ContentCollection::query()->orderBy('name')->pluck('name', 'id')->all() : [])
                    ->bulkToggleable()
                    ->columns(['default' => 1, 'sm' => 2])),
                Toggle::make('with_media')
                    ->label('Include media files')
                    ->helperText('Off: a much smaller file with picture details only.')
                    ->default(true)
                    ->visibleJs("\$get('what') !== 'chosen' || ['pages', 'posts', 'collections'].some((part) => (\$get('parts') ?? []).includes(part))"),
            ])
            ->action(function (array $data): void {
                $parts = ($data['what'] ?? 'site') === 'chosen' ? (array) ($data['parts'] ?? []) : null;

                self::start((bool) $data['with_media'], $parts === null ? null : [
                    'pages' => $this->chosenIds($data, $parts, 'pages'),
                    'posts' => $this->chosenIds($data, $parts, 'posts'),
                    'collections' => $this->chosenIds($data, $parts, 'collections'),
                    'design' => in_array('design', $parts, true),
                    'settings' => in_array('settings', $parts, true),
                    'pricing' => in_array('pricing', $parts, true) && self::plansToExport(),
                ]);
            });
    }

    private static function plansToExport(): bool
    {
        $user = Auth::user();

        return $user instanceof User && PlanTransfer::allowed($user) && PlanTransfer::available();
    }

    /** A list that shows, and counts, only while its part is ticked. */
    private function onlyWith(string $part, CheckboxList $list): CheckboxList
    {
        return $list
            ->markAsRequired()
            // Once it shows: what it worked out while hidden has "Deselect all" on a list with nothing ticked.
            ->extraAlpineAttributes(['x-intersect' => 'checkIfAllCheckboxesAreChecked()'])
            ->required(fn (Get $get) => $get('what') === 'chosen' && in_array($part, (array) $get('parts'), true))
            ->validationMessages(['required' => 'Choose at least one.'])
            ->visibleJs("\$get('what') === 'chosen' && (\$get('parts') ?? []).includes('{$part}')");
    }

    /**
     * Make an export in the background, and say where it will be.
     *
     * @param  array{pages?: list<int>, posts?: list<int>, collections?: list<int>, design?: bool, settings?: bool, pricing?: bool}|null  $only
     */
    public static function start(bool $withMedia, ?array $only = null): void
    {
        $user = Auth::user();
        abort_unless(self::canAccess() && $user instanceof User, 403);

        ExportWebsite::begin($user, $withMedia, $only);
        $ready = config('queue.default') === 'sync';

        Notification::make()
            ->success()
            ->title($ready ? 'Export ready' : 'Export started')
            ->body($ready ? 'Download it under Settings › Import and export.' : 'It appears under Settings › Import and export when it is ready.')
            ->actions([Action::make('open')->label('Open Import and export')->url(self::getUrl())])
            ->send();
    }

    /**
     * @param  class-string<VersionedModel>  $class
     */
    private function itemsField(string $name, string $label, string $class): CheckboxList
    {
        $items = fn () => $class::query()->get(['id', 'draft_title', 'published_slug', 'draft_slug'])
            ->sortBy('draft_title', SORT_NATURAL | SORT_FLAG_CASE)->keyBy('id');

        return $this->onlyWith($name, CheckboxList::make($name)
            ->label($label)
            ->options(fn () => $items()->map(fn (VersionedModel $item) => $item->draft_title)->all())
            ->descriptions(fn () => $items()->map(fn (VersionedModel $item) => ($class === Post::class ? '/blog/' : '/').($item->published_slug ?? $item->draft_slug))->all())
            ->searchable()
            ->bulkToggleable()
            ->columns(['default' => 1, 'sm' => 2, 'lg' => 3])
            ->gridDirection(GridDirection::Row)
            ->extraAttributes(['class' => 'cp-scroll-list']));
    }

    /**
     * @param  array<string, mixed>  $data
     * @param  array<string>  $parts
     * @return list<int>
     */
    private function chosenIds(array $data, array $parts, string $name): array
    {
        return in_array($name, $parts, true) ? array_map(intval(...), array_values((array) ($data[$name] ?? []))) : [];
    }

    /**
     * @return list<array{name: string, size: int, created: int}>
     */
    public function exports(): array
    {
        $disk = Storage::disk(ExportWebsite::DISK);

        return collect($disk->files(ExportWebsite::DIRECTORY))
            ->map(fn (string $path) => [
                'name' => basename($path),
                'size' => $disk->size($path),
                'created' => $disk->lastModified($path),
                'url' => route('website-exports.download', ['name' => basename($path)]),
            ])
            ->filter(fn (array $file) => preg_match(ExportWebsite::FILE_PATTERN, $file['name']) === 1)
            ->sortByDesc('created')
            ->values()
            ->all();
    }

    /**
     * @return list<array{ticket: string, state: string, whole: bool, by: string, at: int}>
     */
    public function unfinished(): array
    {
        return ExportWebsite::unfinished();
    }

    /**
     * Why exports do not get made, or null when all seems well.
     */
    public function exportProblem(): ?string
    {
        if (config('queue.default') === 'sync') {
            return null;
        }

        $problems = app(HealthChecks::class)->backgroundProblems();

        if ($problems !== []) {
            return implode(' ', $problems);
        }

        $unfinished = collect($this->unfinished());
        $waiting = $unfinished->firstWhere('state', ExportWebsite::WAITING);

        // Seen here before the checks notice. One that is being made holds up the others, and that is fine.
        return $waiting !== null && $waiting['at'] < now()->subMinutes(3)->getTimestamp() && $unfinished->where('state', ExportWebsite::RUNNING)->isEmpty()
            ? 'An export was asked for '.Carbon::createFromTimestamp($waiting['at'])->diffForHumans().' and has not started. Make sure a queue worker is running (php artisan queue:work).'
            : null;
    }

    public function forgetExport(string $ticket): void
    {
        abort_unless(self::canAccess(), 403);
        $found = collect($this->unfinished())->firstWhere('ticket', $ticket);

        // Gone already, or it has just started: the list shows what is true now.
        if ($found !== null && $found['state'] !== ExportWebsite::RUNNING) {
            ExportWebsite::forget($ticket);
            Notification::make()->success()->title($found['state'] === ExportWebsite::WAITING ? 'Export cancelled' : 'Removed from the list')->send();
        }
    }

    public function deleteExport(string $name): void
    {
        abort_unless(self::canAccess() && preg_match(ExportWebsite::FILE_PATTERN, $name) === 1, 404);

        Storage::disk(ExportWebsite::DISK)->delete(ExportWebsite::DIRECTORY.'/'.$name);
        Notification::make()->success()->title('Export deleted')->send();
    }

    // ---------------------------------------------------------------------
    // Import
    // ---------------------------------------------------------------------

    public function checkImport(): void
    {
        $this->runImport(dryRun: true);
    }

    public function importAction(): Action
    {
        return Action::make('import')
            ->label('Import')
            ->icon('heroicon-m-arrow-up-tray')
            ->color(fn () => $this->readyToImport() ? 'primary' : 'gray')
            ->disabled(fn () => ! $this->readyToImport())
            ->requiresConfirmation()
            ->modalHeading('Import this file?')
            ->modalDescription(fn () => implode(' ', array_filter([
                $this->contentEffect(),
                ($replaced = collect(['design' => 'the design', 'settings' => 'public settings'])->filter(fn ($label, $key) => $this->data[$key] ?? false))->isEmpty() ? null : Str::ucfirst($replaced->implode(' and ')).' will be replaced.',
                ($plans = count($this->report['pricing'] ?? [])) === 0 ? null : trans_choice('{1}1 change to plans and prices is|[2,*]:count changes to plans and prices are', $plans).' live straight away. The report lists them.',
            ])))
            ->modalSubmitActionLabel('Import')
            ->action(fn () => $this->runImport(dryRun: false));
    }

    /** Whether the chosen file and options passed a check and wait to be imported. */
    public function readyToImport(): bool
    {
        return ($this->report['ok'] ?? false) && ($this->report['dry_run'] ?? false);
    }

    private function contentEffect(): string
    {
        $replaced = count($this->report['updated'] ?? []);

        return match (true) {
            ($this->data['conflicts'] ?? null) !== SiteImporter::OVERWRITE => 'The content is added next to yours. No page or post you have is changed.',
            $replaced > 0 => trans_choice('{1}1 item on this website is replaced straight away.|[2,*]:count items on this website are replaced straight away.', $replaced).' What they had stays in their revision history.',
            default => 'New content is added. Nothing you have is replaced.',
        };
    }

    private function runImport(bool $dryRun): void
    {
        $data = $this->form->getState();
        $file = is_array($data['file']) ? reset($data['file']) : $data['file'];

        if (! $file instanceof TemporaryUploadedFile) {
            Notification::make()->danger()->title('Choose an export file first.')->send();

            return;
        }

        try {
            $this->report = app(SiteImporter::class)->import($this->user(), $file->getRealPath(), [
                'dry_run' => $dryRun,
                'conflicts' => $data['conflicts'],
                'design' => (bool) $data['design'],
                'custom_css' => (bool) ($data['custom_css'] ?? false),
                'settings' => (bool) $data['settings'],
                'pricing' => (bool) ($data['pricing'] ?? false),
            ]);
        } catch (ImportException $e) {
            $this->report = ['ok' => false, 'dry_run' => $dryRun, 'errors' => $e->errors, 'warnings' => [], 'pricing' => [], 'created' => [], 'reused' => [], 'renamed' => [], 'updated' => [], 'unchanged' => [], 'skipped' => []];
        }

        if (! $dryRun && $this->report['ok']) {
            Notification::make()->success()->title('Import finished')->send();
            $this->form->fill(['conflicts' => $data['conflicts'], 'design' => false, 'custom_css' => false, 'settings' => false, 'pricing' => false]);
        }
    }

    // ---------------------------------------------------------------------

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
