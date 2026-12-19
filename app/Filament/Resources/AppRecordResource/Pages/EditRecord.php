<?php

namespace App\Filament\Resources\AppRecordResource\Pages;

use App\Filament\Content\EntryForm;
use App\Filament\Resources\AppRecordResource;
use App\Models\AppRecord;
use App\Models\ContentCollection;
use App\Services\Apps\Records;
use App\Services\Content\Exceptions\ContentConflictException;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord as FilamentEditRecord;
use Filament\Support\Exceptions\Halt;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;

class EditRecord extends FilamentEditRecord
{
    use SavesRecords;

    protected static string $resource = AppRecordResource::class;

    /** The version the form was filled with, so nobody's change is overwritten unseen. */
    #[Locked]
    public int $lockVersion = 0;

    public function collection(): ContentCollection
    {
        return $this->item()->collection;
    }

    public function getTitle(): string|Htmlable
    {
        return $this->item()->name();
    }

    /**
     * People who may only look at records see this page without its buttons.
     */
    protected function authorizeAccess(): void
    {
        abort_unless(Gate::allows('view', $this->item()), 403);
    }

    protected function getFormActions(): array
    {
        return Gate::allows('update', $this->item()) ? parent::getFormActions() : [];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->item();
        $this->lockVersion = $record->lock_version;

        return ['values' => app(EntryForm::class)->toForm($record->collection, $record->values)];
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $item = $this->item()->refresh();
        [$values, $uploads] = $this->toInput($item->collection, $data, $item->values);

        try {
            return $this->guarded(fn () => app(Records::class)->update($this->actor(), $item, $values, $uploads, $this->lockVersion, panel: true));
        } catch (ValidationException $e) {
            throw $this->forForm($e);
        }
    }

    protected function afterSave(): void
    {
        $this->item()->unsetRelation('files');
        $this->fillForm();
    }

    protected function getHeaderActions(): array
    {
        $records = app(Records::class);
        $moves = array_map(fn (array $move) => Action::make("move_{$move['key']}")
            ->label($move['label'])
            ->color('gray')
            ->requiresConfirmation()
            ->modalDescription('Unsaved changes on this page are lost.')
            ->action(function () use ($move): void {
                $this->guarded(fn () => app(Records::class)->move($this->actor(), $this->item()->refresh(), $move['key'], $this->lockVersion, panel: true));
                Notification::make()->title('Now “'.AppRecordResource::statusLabel($this->item()).'”')->success()->send();
                // The buttons depend on the new status.
                $this->redirect(AppRecordResource::getUrl('edit', ['record' => $this->item()]));
            }), $records->moves($this->actor(), $this->item(), panel: true));

        return [
            ...(count($moves) > 3 ? [ActionGroup::make($moves)->label('Change status')->button()] : $moves),
            Action::make('delete')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->visible(fn () => Gate::allows('delete', $this->item()))
                ->requiresConfirmation()
                ->modalDescription('It is deleted for good, with its files and history.')
                ->action(function (): void {
                    $collection = $this->collection();

                    try {
                        app(Records::class)->delete($this->actor(), $this->item(), panel: true);
                    } catch (ValidationException $e) {
                        Notification::make()->title('It was not deleted')->body($e->validator->errors()->first())->danger()->persistent()->send();

                        return;
                    }

                    Notification::make()->title('Deleted')->success()->send();
                    $this->redirect(AppRecordResource::listUrl($collection));
                }),
        ];
    }

    /**
     * @template T
     *
     * @param  callable(): T  $change
     * @return T
     */
    private function guarded(callable $change): mixed
    {
        try {
            return $change();
        } catch (ContentConflictException) {
            Notification::make()
                ->title('Somebody changed this in the meantime')
                ->body('Nothing was saved. Copy what you typed, then reload the page to see the latest version.')
                ->danger()->persistent()->send();

            throw new Halt;
        }
    }

    private function item(): AppRecord
    {
        $record = $this->getRecord();
        abort_unless($record instanceof AppRecord, 404);

        return $record;
    }
}
