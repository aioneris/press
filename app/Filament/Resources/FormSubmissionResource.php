<?php

namespace App\Filament\Resources;

use App\Filament\AdminGroups;
use App\Filament\Resources\FormSubmissionResource\Pages;
use App\Models\Form;
use App\Models\FormSubmission;
use App\Services\Forms\SubmissionExport;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Actions\BulkAction;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Resources\Resource;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Str;

/**
 * What visitors sent through website forms: read, search, archive, export
 * and delete (brief §16.2). Opening one marks it read.
 */
class FormSubmissionResource extends Resource
{
    protected static ?string $model = FormSubmission::class;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-inbox-arrow-down';

    protected static ?int $navigationSort = 4;

    protected static ?string $navigationLabel = 'Submissions';

    protected static ?string $modelLabel = 'submission';

    public static function getNavigationGroup(): ?string
    {
        return AdminGroups::GROW;
    }

    public static function getNavigationBadge(): ?string
    {
        $count = FormSubmission::query()->where('status', 'new')->count();

        return $count > 0 ? (string) $count : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'primary';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'New submissions';
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('created_at')->label('Received')->since()->sortable()
                    ->dateTimeTooltip()
                    ->weight(fn (FormSubmission $record) => $record->status === 'new' ? 'bold' : null),
                TextColumn::make('form_name')->label('Form')->sortable(),
                TextColumn::make('summary')
                    ->label('Answers')
                    ->state(fn (FormSubmission $record) => self::summary($record))
                    ->wrap()
                    ->searchable(query: fn (Builder $query, string $search) => FormSubmission::whereMatches($query, $search)),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state) => FormSubmission::STATUSES[$state] ?? $state)
                    ->color(fn (string $state) => match ($state) {
                        'new' => 'primary',
                        'archived' => 'gray',
                        default => 'success',
                    }),
                IconColumn::make('notification_status')
                    ->label('Email')
                    ->icon(fn (string $state) => match ($state) {
                        'sent' => 'heroicon-o-check-circle',
                        'failed' => 'heroicon-o-exclamation-triangle',
                        'pending' => 'heroicon-o-clock',
                        default => 'heroicon-o-minus',
                    })
                    ->color(fn (string $state) => match ($state) {
                        'sent' => 'success',
                        'failed' => 'danger',
                        default => 'gray',
                    })
                    ->tooltip(fn (FormSubmission $record) => match ($record->notification_status) {
                        'sent' => 'Email sent',
                        'failed' => 'Email failed: '.$record->notification_error,
                        'pending' => 'Email queued',
                        default => 'No email set up',
                    }),
            ])
            ->defaultSort('created_at', 'desc')
            ->filters([
                SelectFilter::make('form')
                    ->label('Form')
                    ->options(fn () => Form::query()->orderBy('name')->pluck('name', 'id')->all())
                    ->query(fn (Builder $query, array $data) => filled($data['value'] ?? null) ? $query->where('form_id', $data['value']) : $query),
            ])
            ->recordAction('view')
            ->recordActions([
                Action::make('view')
                    ->label('Open')
                    ->icon('heroicon-o-eye')
                    ->color('gray')
                    ->modalHeading(fn (FormSubmission $record) => $record->form_name)
                    ->modalDescription(fn (FormSubmission $record) => 'Received '.$record->created_at?->toDayDateTimeString())
                    ->modalContent(fn (FormSubmission $record) => view('filament.forms.submission', ['submission' => $record]))
                    ->mountUsing(function (FormSubmission $record): void {
                        if ($record->status === 'new') {
                            $record->forceFill(['status' => 'read', 'read_at' => now()])->save();
                        }
                    })
                    ->modalSubmitAction(false)
                    ->modalCancelActionLabel('Close'),
                ActionGroup::make([
                    Action::make('markUnread')
                        ->label('Mark as new')
                        ->icon('heroicon-o-envelope')
                        ->visible(fn (FormSubmission $record) => $record->status === 'read')
                        ->action(fn (FormSubmission $record) => $record->forceFill(['status' => 'new', 'read_at' => null])->save()),
                    Action::make('archive')
                        ->icon('heroicon-o-archive-box')
                        ->visible(fn (FormSubmission $record) => $record->status !== 'archived')
                        ->action(fn (FormSubmission $record) => $record->forceFill(['status' => 'archived', 'read_at' => $record->read_at ?? now()])->save()),
                    Action::make('unarchive')
                        ->label('Move to inbox')
                        ->icon('heroicon-o-inbox')
                        ->visible(fn (FormSubmission $record) => $record->status === 'archived')
                        ->action(fn (FormSubmission $record) => $record->forceFill(['status' => 'read'])->save()),
                    DeleteAction::make(),
                ]),
            ])
            ->toolbarActions([
                BulkActionGroup::make([
                    BulkAction::make('markRead')
                        ->label('Mark as read')
                        ->icon('heroicon-o-envelope-open')
                        ->action(fn (Collection $records) => self::setStatus($records, 'read'))
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('archive')
                        ->icon('heroicon-o-archive-box')
                        ->action(fn (Collection $records) => self::setStatus($records, 'archived'))
                        ->deselectRecordsAfterCompletion(),
                    BulkAction::make('export')
                        ->label('Export as CSV')
                        ->icon('heroicon-o-arrow-down-tray')
                        ->action(fn (Collection $records) => app(SubmissionExport::class)->download($records, 'form-submissions-'.now()->format('Y-m-d').'.csv')),
                    DeleteBulkAction::make(),
                ]),
            ])
            ->emptyStateHeading('No submissions')
            ->emptyStateDescription('What visitors send through your website forms appears here.');
    }

    public static function summary(FormSubmission $record): string
    {
        $answers = [];

        foreach ($record->fields as $field) {
            if (in_array($field['type'], ['checkbox', 'consent'], true)) {
                continue;
            }

            if (($answer = $record->answer($field['key'])) !== '') {
                $answers[] = $answer;
            }

            if (count($answers) === 3) {
                break;
            }
        }

        return Str::limit(implode(' · ', $answers), 140);
    }

    /**
     * @param  Collection<int, FormSubmission>  $records
     */
    private static function setStatus(Collection $records, string $status): void
    {
        FormSubmission::query()->whereKey($records->modelKeys())->update([
            'status' => $status,
            'read_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public static function canCreate(): bool
    {
        return false;
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ManageSubmissions::route('/'),
        ];
    }
}
