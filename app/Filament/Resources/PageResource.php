<?php

namespace App\Filament\Resources;

use App\Filament\AdminGroups;
use App\Filament\Content\ContentForm;
use App\Filament\Content\ContentTable;
use App\Filament\Resources\PageResource\Pages;
use App\Models\Page;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\SoftDeletingScope;

class PageResource extends Resource
{
    protected static ?string $model = Page::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-document';

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::PUBLISH;

    protected static ?int $navigationSort = 1;

    protected static ?string $recordTitleAttribute = 'draft_title';

    public static function form(Schema $schema): Schema
    {
        return $schema->schema(ContentForm::schema(isPost: false));
    }

    public static function table(Table $table): Table
    {
        return ContentTable::configure($table, isPost: false);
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
            'index' => Pages\ListPages::route('/'),
            'create' => Pages\CreatePage::route('/create'),
            'edit' => Pages\EditPage::route('/{record}/edit'),
            'revisions' => Pages\PageRevisions::route('/{record}/history'),
        ];
    }
}
