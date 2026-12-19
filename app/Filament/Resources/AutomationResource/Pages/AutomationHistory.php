<?php

namespace App\Filament\Resources\AutomationResource\Pages;

use App\Filament\Resources\AutomationResource;
use App\Models\AutomationRun;
use App\Services\Automations\Automations;
use App\Services\Automations\Messages;
use App\Services\Automations\Runner;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\ManageRelatedRecords;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

/**
 * Every time an automation ran, what it did and what went wrong.
 */
class AutomationHistory extends ManageRelatedRecords
{
    use SwitchesAutomation;

    private const STATUSES = [
        AutomationRun::WAITING => ['Waiting', 'warning'], AutomationRun::RUNNING => ['Running', 'info'], AutomationRun::DONE => ['Done', 'success'],
        AutomationRun::FAILED => ['Failed', 'danger'], AutomationRun::STOPPED => ['Stopped', 'gray'],
    ];

    protected static string $resource = AutomationResource::class;

    protected static string $relationship = 'runs';

    protected static ?string $breadcrumb = 'History';

    public function getTitle(): string
    {
        return $this->automation()->name;
    }

    public function getSubheading(): string
    {
        return 'History. Kept for '.Automations::KEEP_DAYS.' days.';
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->switchAction(),
            Action::make('edit')->icon('heroicon-o-pencil-square')->color('gray')->url(fn () => AutomationResource::getUrl('edit', ['record' => $this->automation()])),
        ];
    }

    public function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn (Builder $query) => $query->with(['automation.collection']))
            ->defaultSort('id', 'desc')
            ->poll('15s')
            ->columns([
                TextColumn::make('created_at')->label('Started')->since()->dateTimeTooltip(),
                TextColumn::make('subject_id')->label('About')->state(fn (AutomationRun $record) => $record->automation->collection->singular.' '.$record->subject_id)
                    ->url(fn (AutomationRun $record) => ($item = Runner::item($record->subject_type, $record->subject_id)) !== null && auth()->user()?->can('view', $item)
                        ? app(Messages::class)->link(null, $item, staff: true) : null),
                TextColumn::make('status')->badge()
                    ->formatStateUsing(fn (string $state) => self::STATUSES[$state][0] ?? $state)
                    ->color(fn (string $state) => self::STATUSES[$state][1] ?? 'gray')
                    ->description(fn (AutomationRun $record) => $record->status !== AutomationRun::WAITING ? null
                        : ($record->next_at === null ? 'Until it is switched on' : ($record->attempts > 0 ? 'Tries again '.$record->next_at->diffForHumans() : null))),
                TextColumn::make('error')->label('What happened')->wrap()->placeholder('—'),
            ])
            ->filters([SelectFilter::make('status')->options(array_map(fn (array $status) => $status[0], self::STATUSES))])
            ->recordAction('details')
            ->recordActions([
                Action::make('details')
                    ->icon('heroicon-o-eye')->color('gray')
                    ->modalHeading('What it did')
                    ->modalSubmitAction(false)->modalCancelActionLabel('Close')
                    ->modalContent(fn (AutomationRun $record) => view('filament.app.automation-run', ['run' => $record->load('steps.person')])),
                Action::make('retry')->label('Try again')->icon('heroicon-o-arrow-path')
                    ->visible(fn (AutomationRun $record) => $record->status === AutomationRun::FAILED)
                    ->requiresConfirmation()->modalDescription('It carries on where it failed. What went well is not done again.')
                    ->action(fn (AutomationRun $record) => app(Automations::class)->retry($this->actor(), $record)
                        && Notification::make()->title($this->automation()->isEnabled() ? 'Trying again' : 'It runs once the automation is switched on')->success()->send()),
                Action::make('stop')->icon('heroicon-o-stop')->color('danger')
                    ->visible(fn (AutomationRun $record) => $record->status === AutomationRun::WAITING)
                    ->requiresConfirmation()->modalDescription('What it has not done yet is left out.')
                    ->action(fn (AutomationRun $record) => app(Automations::class)->stop($this->actor(), $record)),
            ])
            ->emptyStateIcon('heroicon-o-clock')
            ->emptyStateHeading('It has not run yet')
            ->emptyStateDescription('Each time it runs appears here, with what it did.');
    }
}
