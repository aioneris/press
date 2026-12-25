<?php

namespace App\Filament\Resources;

use App\Filament\AdminGroups;
use App\Filament\Content\BlockForm;
use App\Filament\Resources\ReusableSectionResource\Pages;
use App\Models\ReusableSection;
use App\Services\Content\ReusableSections;
use Filament\Actions\EditAction;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\View;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * Reusable sections (brief §8): blocks made once and shown on many pages.
 */
class ReusableSectionResource extends Resource
{
    protected static ?string $model = ReusableSection::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-square-2-stack';

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::PUBLISH;

    protected static ?int $navigationSort = 3;

    protected static ?string $navigationLabel = 'Reusable sections';

    protected static ?string $modelLabel = 'reusable section';

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->schema([
            Section::make('Section')
                ->icon('heroicon-o-square-2-stack')
                ->description('Shown with the Reusable section block. Publishing updates every page using it.')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('name')->required()->maxLength(120)->placeholder('Newsletter sign-up'),
                    TextInput::make('description')->label('Note for editors')->maxLength(255)->placeholder('Where it is meant to go'),
                ]),
            Section::make('Blocks')
                ->icon('heroicon-o-squares-plus')
                ->schema([BlockForm::builder()->label('Blocks')->hiddenLabel()]),
            Section::make('Used on')
                ->icon('heroicon-o-link')
                ->description('Pages, posts and sections showing this section.')
                ->collapsible()
                ->visibleOn('edit')
                ->schema([View::make('filament.sections.usage')]),
            Section::make('Version history')
                ->icon('heroicon-o-clock')
                ->description('Restoring a version makes it the draft; publish to put it live.')
                ->collapsible()
                ->collapsed()
                ->visibleOn('edit')
                ->schema([View::make('filament.sections.versions')]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable()->weight('semibold')
                    ->description(fn (ReusableSection $record) => $record->description),
                TextColumn::make('status')
                    ->state(fn (ReusableSection $record) => match (true) {
                        ! $record->isLive() => 'Not published',
                        $record->hasUnpublishedChanges() => 'Unpublished changes',
                        default => 'Live',
                    })
                    ->badge()
                    ->color(fn (string $state) => match ($state) {
                        'Live' => 'success',
                        'Unpublished changes' => 'warning',
                        default => 'gray',
                    }),
                TextColumn::make('usage')
                    ->label('Used on')
                    ->state(fn (ReusableSection $record) => count(app(ReusableSections::class)->usage($record)))
                    ->formatStateUsing(fn (int $state) => $state === 0 ? 'Not used' : $state.' '.str('place')->plural($state)),
                TextColumn::make('updated_at')->label('Changed')->since()->sortable(),
            ])
            ->defaultSort('name')
            ->recordActions([EditAction::make()])
            ->emptyStateHeading('No reusable sections yet')
            ->emptyStateDescription('Make a banner, call to action or sign-up once, then show it on many pages.');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListReusableSections::route('/'),
            'create' => Pages\CreateReusableSection::route('/create'),
            'edit' => Pages\EditReusableSection::route('/{record}/edit'),
        ];
    }
}
