<?php

namespace App\Filament\Resources;

use App\Filament\AdminGroups;
use App\Filament\Resources\RedirectResource\Pages;
use App\Models\Redirect;
use App\Services\Website\Redirects;
use Closure;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Columns\ToggleColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;

/**
 * Redirects from old addresses (brief §14.6). Saved through the Redirects
 * service, which rejects loops, reserved addresses and unsafe destinations
 * and collapses chains.
 */
class RedirectResource extends Resource
{
    protected static ?string $model = Redirect::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-arrow-uturn-right';

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::PUBLISH;

    protected static ?int $navigationSort = 5;

    public static function form(Schema $schema): Schema
    {
        return $schema->schema([
            TextInput::make('source_path')
                ->label('Old address')
                ->prefix(url('/'))
                ->placeholder('/old-page')
                ->helperText('Only used when nothing is published at this address.')
                ->required()
                ->maxLength(500)
                ->rule(self::serviceRule('source_path')),
            TextInput::make('destination')
                ->label('Send visitors to')
                ->placeholder('/new-page or https://example.com/page')
                ->required()
                ->maxLength(2048)
                ->rule(self::serviceRule('destination')),
            Grid::make(2)->schema([
                Select::make('status_code')
                    ->label('Type')
                    ->options(Redirects::STATUSES)
                    ->default(301)
                    ->selectablePlaceholder(false)
                    ->helperText('301 for moves that last; 302 while something is temporary.')
                    ->required(),
                Toggle::make('is_enabled')->label('Enabled')->default(true)->inline(false),
            ]),
        ])->columns(1);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->defaultSort('updated_at', 'desc')
            ->columns([
                TextColumn::make('source_path')->label('Old address')->searchable()->weight('medium')
                    ->description(fn (Redirect $record) => $record->automatic ? 'Created when the slug changed' : null),
                TextColumn::make('destination')->label('Goes to')->searchable()
                    ->formatStateUsing(fn (string $state) => Str::limit($state, 60))
                    ->icon(fn (Redirect $record) => $record->isExternal() ? 'heroicon-m-arrow-top-right-on-square' : null),
                TextColumn::make('status_code')->label('Type')->badge()
                    ->color(fn (int $state) => $state === 301 ? 'success' : 'warning'),
                TextColumn::make('hits')->label('Visits')->numeric()->sortable()
                    ->description(fn (Redirect $record) => $record->last_hit_at ? 'Last '.$record->last_hit_at->diffForHumans() : null),
                ToggleColumn::make('is_enabled')->label('On'),
            ])
            ->filters([
                SelectFilter::make('automatic')->label('Created')->options(['1' => 'Automatically', '0' => 'By hand']),
                SelectFilter::make('status_code')->label('Type')->options(Redirects::STATUSES),
            ])
            ->recordActions([
                Action::make('test')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('gray')
                    ->url(fn (Redirect $record) => url($record->source_path))
                    ->openUrlInNewTab(),
                EditAction::make()
                    ->using(fn (Redirect $record, array $data) => app(Redirects::class)->save(Auth::user(), $data, $record)),
                Action::make('delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Visitors using the old address will see "page not found".')
                    ->visible(fn (Redirect $record) => Auth::user()->can('delete', $record))
                    ->action(fn (Redirect $record) => app(Redirects::class)->delete(Auth::user(), $record)),
            ])
            ->toolbarActions([
                BulkAction::make('deleteSelected')
                    ->label('Delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => self::deleteMany($records)),
            ])
            ->emptyStateHeading('No redirects')
            ->emptyStateDescription('Pages and posts that change their address get one automatically.');
    }

    /**
     * @param  Collection<int, Redirect>  $records
     */
    private static function deleteMany(Collection $records): void
    {
        foreach ($records as $record) {
            app(Redirects::class)->delete(Auth::user(), $record);
        }

        Notification::make()->title($records->count().' deleted')->success()->send();
    }

    /**
     * Runs the service's checks for one field, so the form shows its message.
     */
    private static function serviceRule(string $field): Closure
    {
        return fn (Get $get, ?Redirect $record): Closure => function (string $attribute, mixed $value, Closure $fail) use ($get, $record, $field): void {
            $errors = app(Redirects::class)->errors([
                'source_path' => $get('source_path'),
                'destination' => $get('destination'),
                'status_code' => $get('status_code'),
            ], $record);

            if (isset($errors[$field])) {
                $fail($errors[$field]);
            }
        };
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageRedirects::route('/'),
        ];
    }
}
