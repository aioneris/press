<?php

namespace App\Filament\Resources;

use App\Filament\AdminGroups;
use App\Filament\Content\ContentTable;
use App\Filament\Content\EntryForm;
use App\Filament\Resources\EntryResource\Pages;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Support\Features;
use Filament\Navigation\NavigationItem;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

use function Filament\Support\original_request;

/**
 * Entries of every collection. Each collection has its own item in the
 * menu, and its own list and form (?collection=key).
 */
class EntryResource extends Resource
{
    protected static ?string $model = Entry::class;

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::WRITE;

    protected static ?string $recordTitleAttribute = 'draft_title';

    protected static ?string $modelLabel = 'entry';

    public static function canAccess(): bool
    {
        return Features::module('collections') && parent::canAccess();
    }

    /**
     * @return array<NavigationItem>
     */
    public static function getNavigationItems(): array
    {
        $open = original_request()->routeIs(static::getRouteBaseName().'.*') ? self::openCollection() : null;

        return ContentCollection::query()->where('kind', ContentCollection::KIND_CONTENT)->orderBy('name')->get(['id', 'key', 'name'])
            ->map(fn (ContentCollection $collection, int $index) => NavigationItem::make($collection->name)
                ->group(static::getNavigationGroup())
                ->icon('heroicon-o-rectangle-stack')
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
            : Entry::query()->withTrashed()->with('collection')->find($record)?->collection->key;
    }

    public static function listUrl(ContentCollection $collection): string
    {
        return $collection->holdsRecords() ? AppRecordResource::listUrl($collection) : static::getUrl('index', ['collection' => $collection->key]);
    }

    public static function form(Schema $schema): Schema
    {
        $livewire = $schema->getLivewire();
        $collection = method_exists($livewire, 'collection') ? $livewire->collection() : null;

        return $schema->schema($collection instanceof ContentCollection ? app(EntryForm::class)->schema($collection) : []);
    }

    public static function table(Table $table): Table
    {
        $livewire = $table->getLivewire();
        $collection = $livewire instanceof Pages\ListEntries ? $livewire->collection() : null;

        return ContentTable::configure($table, isPost: false, collection: $collection);
    }

    public static function getRecordRouteBindingEloquentQuery(): Builder
    {
        return parent::getRecordRouteBindingEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->withoutGlobalScopes([SoftDeletingScope::class]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListEntries::route('/'),
            'create' => Pages\CreateEntry::route('/create'),
            'edit' => Pages\EditEntry::route('/{record}/edit'),
            'revisions' => Pages\EntryRevisions::route('/{record}/history'),
        ];
    }
}
