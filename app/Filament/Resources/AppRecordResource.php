<?php

namespace App\Filament\Resources;

use App\Enums\EntryFieldType;
use App\Filament\AdminGroups;
use App\Filament\Content\EntryForm;
use App\Filament\Resources\AppRecordResource\Pages;
use App\Models\AppFile;
use App\Models\AppRecord;
use App\Models\AppRecordEvent;
use App\Models\ContentCollection;
use App\Models\User;
use App\Services\Apps\Records;
use App\Services\Apps\Relationships;
use App\Services\Collections\EntryFields;
use App\Services\Collections\FieldFilters;
use App\Services\Search\DatabaseSearch;
use App\Support\Features;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Toggle;
use Filament\Navigation\NavigationItem;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Throwable;

use function Filament\Support\original_request;

/**
 * Records of every app collection, such as applications. Each collection
 * has its own item in the menu, and its own list and form. Everything is
 * saved through App\Services\Apps\Records.
 */
class AppRecordResource extends Resource
{
    protected static ?string $model = AppRecord::class;

    protected static ?string $slug = 'records';

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::APPS;

    protected static ?string $modelLabel = 'record';

    public static function canAccess(): bool
    {
        return Features::apps() && parent::canAccess();
    }

    /**
     * @return array<NavigationItem>
     */
    public static function getNavigationItems(): array
    {
        $open = original_request()->routeIs(static::getRouteBaseName().'.*') ? self::openCollection() : null;

        return ContentCollection::query()->where('kind', ContentCollection::KIND_RECORD)->orderBy('name')->get(['id', 'key', 'name'])
            ->map(fn (ContentCollection $collection, int $index) => NavigationItem::make($collection->name)
                ->group(static::getNavigationGroup())
                ->icon('heroicon-o-inbox-stack')
                ->sort($index)
                ->isActiveWhen(fn () => $open === $collection->key)
                ->url(self::listUrl($collection)))
            ->all();
    }

    private static function openCollection(): ?string
    {
        $record = original_request()->route('record');

        return $record === null
            ? (is_string($key = original_request()->query('collection')) ? $key : null)
            : AppRecord::query()->with('collection')->find($record)?->collection->key;
    }

    public static function listUrl(ContentCollection $collection): string
    {
        return static::getUrl('index', ['collection' => $collection->key]);
    }

    public static function form(Schema $schema): Schema
    {
        $livewire = $schema->getLivewire();
        $collection = method_exists($livewire, 'collection') ? $livewire->collection() : null;

        if (! $collection instanceof ContentCollection) {
            return $schema;
        }

        return $schema->columns(1)->schema([
            Grid::make(['default' => 1, 'lg' => 3])->schema([
                Section::make($collection->singular)
                    ->columnSpan(['lg' => 2])
                    ->columns(['default' => 1, 'md' => 2])
                    ->schema($collection->fields() === []
                        ? [Text::make('This collection has no fields yet.')->color('gray')]
                        : array_map(self::input(...), $collection->fields())),
                Group::make([
                    Section::make('About it')->schema([
                        Text::make(fn (?AppRecord $record) => 'Status: '.self::statusLabel($record))->visible(fn (?AppRecord $record) => $record !== null && $collection->app()['statuses'] !== []),
                        Text::make(fn (?AppRecord $record) => 'Made '.$record?->created_at?->toDayDateTimeString())->color('gray')->visible(fn (?AppRecord $record) => $record !== null),
                        // Set once: whose record it is never changes by accident.
                        Select::make('owner_id')
                            ->label('Belongs to')
                            ->placeholder('Nobody')
                            ->searchable()
                            ->getSearchResultsUsing(self::findMembers(...))
                            ->getOptionLabelUsing(fn (mixed $value) => User::query()->find($value)?->email)
                            ->visible(fn (string $operation) => $operation === 'create' && Gate::allows('viewAny', User::class))
                            ->helperText('The member who sees it as their own.'),
                        Text::make(fn (?AppRecord $record) => 'Belongs to: '.($record?->owner === null ? 'nobody' : $record->owner->name.' ('.$record->owner->email.')'))->visible(fn (?AppRecord $record) => $record !== null),
                    ]),
                    Section::make('History')
                        ->collapsible()
                        ->visible(fn (?AppRecord $record) => $record !== null)
                        ->schema(fn (?AppRecord $record) => $record === null ? [] : self::history($record)),
                ])->columnSpan(['lg' => 1]),
            ]),
        ]);
    }

    /**
     * @return array<int, string>
     */
    public static function findMembers(string $search): array
    {
        $like = '%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $search).'%';
        // ILIKE on PostgreSQL, whose LIKE minds capitals; MySQL's and SQLite's do not.
        $operator = (new User)->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE';

        return User::query()->where(fn ($query) => $query->whereRaw("email {$operator} ? ESCAPE '!'", [$like])->orWhereRaw("name {$operator} ? ESCAPE '!'", [$like]))
            ->orderBy('email')->limit(20)->pluck('email', 'id')->all();
    }

    /**
     * The input for a field. Files belong to the record alone, so they are
     * uploaded here instead of chosen from the media library.
     *
     * @param  array<string, mixed>  $field
     */
    private static function input(array $field): Field|Group
    {
        $type = EntryFieldType::from($field['type']);

        if (! $type->isMedia()) {
            return app(EntryForm::class)->component($field);
        }

        $key = $field['key'];
        $current = fn (?AppRecord $record): ?AppFile => $record?->files->firstWhere('id', $record->values[$key] ?? null);

        return Group::make([
            FileUpload::make("uploads.{$key}")
                ->label($field['label'])
                ->storeFiles(false)
                ->required(fn (?AppRecord $record) => $field['required'] && $current($record) === null)
                ->helperText(fn (?AppRecord $record) => ($file = $current($record)) === null ? $field['help'] : new HtmlString('Now: <a href="'.e($file->url()).'" target="_blank" class="underline">'.e($file->filename).'</a>. Choose another file to replace it.')),
            Toggle::make("removed.{$key}")->label('Remove the file')->visible(fn (?AppRecord $record) => ! $field['required'] && $current($record) !== null),
        ]);
    }

    /**
     * @return list<Text>
     */
    private static function history(AppRecord $record): array
    {
        $labels = array_column($record->collection->fields(), 'label', 'key');
        $statuses = array_column($record->collection->app()['statuses'], 'label', 'key');

        return $record->events()->with('actor')->latest('id')->limit(50)->get()->map(function (AppRecordEvent $event) use ($labels, $statuses): Text {
            $what = match ($event->event) {
                AppRecordEvent::CREATED => 'Made',
                AppRecordEvent::MOVED => ($statuses[$event->details['from'] ?? ''] ?? 'No status').' → '.($statuses[$event->details['to'] ?? ''] ?? $event->details['to'] ?? ''),
                default => 'Changed: '.implode(', ', array_map(fn (string $key) => $labels[$key] ?? $key, $event->details['fields'] ?? [])),
            };

            return Text::make($what.' · '.($event->actor->name ?? (isset($event->details['automation']) ? 'Automation “'.$event->details['automation'].'”' : 'A guest')).' · '.$event->created_at?->diffForHumans())->color('gray');
        })->all();
    }

    public static function statusLabel(?AppRecord $record): string
    {
        return $record === null ? '' : (array_column($record->collection->app()['statuses'], 'label', 'key')[$record->status ?? ''] ?? 'None');
    }

    public static function table(Table $table): Table
    {
        $livewire = $table->getLivewire();
        $collection = $livewire instanceof Pages\ListRecords ? $livewire->collection() : null;

        if ($collection === null) {
            return $table;
        }

        $statuses = array_column($collection->app()['statuses'], 'label', 'key');
        $fields = array_values(array_filter($collection->fields(), fn (array $field) => ! in_array($field['type'], ['rich_text', 'image', 'file'], true) && $field['key'] !== $collection->app()['title_field']));

        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['owner', 'collection.schema']))
            ->defaultSort('id', 'desc')
            ->searchable()
            ->searchUsing(fn (Builder $query, string $search) => app(FieldFilters::class)->search($query, DatabaseSearch::words($search)))
            ->columns([
                TextColumn::make('label')->label('Name')->state(fn (AppRecord $record) => $record->name())->weight('semibold')->wrap(),
                TextColumn::make('status')->badge()->color('gray')->formatStateUsing(fn (string $state) => $statuses[$state] ?? $state)->visible($statuses !== []),
                TextColumn::make('owner.name')->label('Belongs to')->placeholder('Nobody')->description(fn (AppRecord $record) => $record->owner?->email),
                ...array_map(fn (array $field, int $index) => TextColumn::make("field_{$field['key']}")
                    ->label($field['label'])
                    ->state(fn (AppRecord $record) => self::text($field, $record->values[$field['key']] ?? null))
                    ->limit(60)
                    ->toggleable(isToggledHiddenByDefault: $index > 2), $fields, array_keys($fields)),
                TextColumn::make('created_at')->label('Made')->since()->sortable(['id']),
            ])
            ->filters($statuses === [] ? [] : [SelectFilter::make('status')->options($statuses)])
            ->recordActions([EditAction::make()->label('Open')->icon('heroicon-o-eye')])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('delete')
                        ->label('Delete')
                        ->icon('heroicon-o-trash')
                        ->color('danger')
                        ->visible(fn () => Auth::user()?->can('delete_record'))
                        ->requiresConfirmation()
                        ->modalDescription('They are deleted for good, with their files and history.')
                        ->deselectRecordsAfterCompletion()
                        ->action(fn (Collection $records) => self::deleteMany($records)),
                ]),
            ])
            ->emptyStateIcon('heroicon-o-inbox-stack')
            ->emptyStateHeading('Nothing here yet')
            ->emptyStateDescription('What members add through your website appears here.');
    }

    /**
     * @param  Collection<int, AppRecord>  $records
     */
    private static function deleteMany(Collection $records): void
    {
        /** @var User $actor */
        $actor = Auth::user();
        [$deleted, $kept] = [0, 0];

        foreach ($records as $record) {
            try {
                // A linked record may be gone by the time it is its turn.
                ($fresh = $record->fresh()) === null ?: app(Records::class)->delete($actor, $fresh, panel: true);
                $deleted++;
            } catch (Throwable) {
                $kept++;
            }
        }

        Notification::make()
            ->title(trans_choice('{0}Nothing was deleted|{1}1 deleted|[2,*]:count deleted', $deleted))
            ->body($kept > 0 ? trans_choice('{1}1 was kept: something still links to it.|[2,*]:count were kept: something still links to them.', $kept) : null)
            ->color($kept > 0 ? 'warning' : 'success')
            ->send();
    }

    /**
     * A value as staff read it in a list or an export.
     *
     * @param  array<string, mixed>  $field
     */
    public static function text(array $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return $field['type'] === EntryFieldType::Relationship->value
            ? implode(', ', app(Relationships::class)->titles($field, array_map(intval(...), array_values((array) $value))))
            : app(EntryFields::class)->text($field, $value);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListRecords::route('/'),
            'create' => Pages\CreateRecord::route('/create'),
            'edit' => Pages\EditRecord::route('/{record}/edit'),
        ];
    }
}
