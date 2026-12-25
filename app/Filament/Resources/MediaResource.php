<?php

namespace App\Filament\Resources;

use App\Enums\MediaVisibility;
use App\Filament\AdminGroups;
use App\Filament\Resources\MediaResource\Pages;
use App\Models\Media;
use App\Services\Media\MediaLibrary;
use App\Services\Media\MediaUsage;
use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Resource;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The media library. Files are only added through MediaUploader (see the
 * Upload action on the list page) and only removed when unused.
 */
class MediaResource extends Resource
{
    protected static ?string $model = Media::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-photo';

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::WRITE;

    protected static ?int $navigationSort = 95;

    protected static ?string $navigationLabel = 'Media library';

    protected static ?string $modelLabel = 'file';

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount('references')->with(MediaUsage::eagerLoads()))
            ->defaultSort('created_at', 'desc')
            ->columns([
                ImageColumn::make('preview')
                    ->label('')
                    // A full address: the column takes "/storage/..." for a file name and shows nothing.
                    ->state(fn (Media $record) => $record->isImage() && $record->url() !== '' ? url($record->url()) : null)
                    ->square()
                    ->size(56),
                TextColumn::make('filename')->searchable()->weight('medium')
                    ->description(fn (Media $record) => $record->alt_text ?: ($record->isImage() ? 'No alternative text' : null))
                    ->copyable(fn (Media $record) => $record->visibility === MediaVisibility::Public)
                    ->copyableState(fn (Media $record) => url($record->url()))
                    ->copyMessage('Link copied')
                    ->tooltip(fn (Media $record) => $record->visibility === MediaVisibility::Public ? 'Click to copy the link' : null),
                TextColumn::make('visibility')->badge()->formatStateUsing(fn (MediaVisibility $state, Media $record) => $record->awaits_approval ? 'Waiting for approval' : ucfirst($state->value))
                    ->color(fn (MediaVisibility $state) => $state === MediaVisibility::Public ? 'success' : 'warning'),
                TextColumn::make('dimensions')->state(fn (Media $record) => $record->width ? "{$record->width} × {$record->height}" : '—'),
                TextColumn::make('size')->formatStateUsing(fn (int $state) => Number::fileSize($state))->sortable(),
                TextColumn::make('usage')
                    ->label('Used in')
                    ->state(fn (Media $record) => self::usageSummary($record))
                    ->badge()
                    ->color(fn (Media $record) => self::usageColor($record))
                    ->action(Action::make('usage')
                        ->modalHeading(fn (Media $record) => 'Where '.$record->filename.' is used')
                        ->modalDescription('Pages and posts with a saved version that uses this file.')
                        ->modalContent(fn (Media $record) => view('filament.media.usage', ['usage' => app(MediaUsage::class)->for($record)]))
                        ->modalWidth('lg')
                        ->modalSubmitAction(false)
                        ->modalCancelActionLabel('Close')),
                TextColumn::make('created_at')->label('Uploaded')->since()->sortable(),
            ])
            ->filters([
                SelectFilter::make('visibility')->options([
                    MediaVisibility::Public->value => 'Public',
                    MediaVisibility::Private->value => 'Private',
                ]),
                SelectFilter::make('type')
                    ->options(['image' => 'Images', 'document' => 'Documents'])
                    ->query(fn ($query, array $data) => match ($data['value'] ?? null) {
                        'image' => $query->where('mime_type', 'like', 'image/%'),
                        'document' => $query->where('mime_type', 'not like', 'image/%'),
                        default => $query,
                    }),
            ])
            ->toolbarActions([
                BulkAction::make('deleteUnused')
                    ->label('Delete unused')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->modalDescription('Files used by any saved page or post version are kept.')
                    ->visible(fn () => Auth::user()->can('deleteAny', Media::class))
                    ->deselectRecordsAfterCompletion()
                    ->action(fn (Collection $records) => self::deleteUnused($records)),
            ])
            ->recordActions([
                Action::make('details')
                    ->label('Edit details')
                    ->icon('heroicon-o-pencil-square')
                    ->visible(fn (Media $record) => Auth::user()->can('update', $record))
                    ->fillForm(fn (Media $record) => ['alt_text' => $record->alt_text, 'caption' => $record->caption])
                    ->schema([
                        TextInput::make('alt_text')->label('Alternative text')->maxLength(500)
                            ->helperText('Describe the image for people who cannot see it.'),
                        Textarea::make('caption')->maxLength(2000)->rows(2),
                    ])
                    ->action(fn (Media $record, array $data) => app(MediaLibrary::class)->updateDetails(Auth::user(), $record, $data['alt_text'] ?: null, $data['caption'] ?: null)),
                Action::make('open')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->color('gray')
                    ->url(fn (Media $record) => $record->url())
                    ->openUrlInNewTab(),
                Action::make('delete')
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->visible(fn (Media $record) => Auth::user()->can('delete', $record))
                    ->disabled(fn (Media $record) => $record->references_count > 0)
                    ->tooltip(fn (Media $record) => $record->references_count > 0 ? 'Used by saved content. Remove it from that content first.' : null)
                    ->requiresConfirmation()
                    ->action(function (Media $record): void {
                        try {
                            app(MediaLibrary::class)->delete(Auth::user(), $record);
                            Notification::make()->title('File deleted')->success()->send();
                        } catch (ValidationException $e) {
                            Notification::make()->title($e->getMessage())->danger()->send();
                        }
                    }),
            ]);
    }

    private static function usageSummary(Media $record): string
    {
        $usage = app(MediaUsage::class)->for($record, withPlaces: false);

        if ($usage === []) {
            return 'Not used';
        }

        $first = $usage[0]['title'];

        return count($usage) > 1 ? Str::limit($first, 24).' +'.(count($usage) - 1) : Str::limit($first, 30);
    }

    private static function usageColor(Media $record): string
    {
        $usage = app(MediaUsage::class)->for($record, withPlaces: false);

        return $usage === [] ? 'gray' : MediaUsage::STATE_COLORS[$usage[0]['state']];
    }

    /**
     * @param  Collection<int, Media>  $records
     */
    private static function deleteUnused(Collection $records): void
    {
        $deleted = 0;
        $kept = 0;

        foreach ($records as $record) {
            if (! Auth::user()->can('delete', $record)) {
                $kept++;

                continue;
            }

            try {
                app(MediaLibrary::class)->delete(Auth::user(), $record);
                $deleted++;
            } catch (ValidationException) {
                $kept++;
            }
        }

        Notification::make()
            ->title($deleted === 1 ? '1 file deleted' : "{$deleted} files deleted")
            ->body($kept > 0 ? "{$kept} kept because they are in use or you cannot delete them." : null)
            ->color($deleted > 0 ? 'success' : 'warning')
            ->icon($deleted > 0 ? 'heroicon-o-check-circle' : 'heroicon-o-exclamation-triangle')
            ->send();
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageMedia::route('/'),
        ];
    }
}
