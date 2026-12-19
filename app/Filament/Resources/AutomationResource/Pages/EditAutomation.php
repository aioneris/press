<?php

namespace App\Filament\Resources\AutomationResource\Pages;

use App\Filament\Resources\AutomationResource;
use App\Filament\Resources\AutomationResource\AutomationForm;
use App\Services\Automations\Automations;
use Filament\Actions\Action;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class EditAutomation extends EditRecord
{
    use SwitchesAutomation;

    protected static string $resource = AutomationResource::class;

    public function getSubheading(): string
    {
        return $this->automation()->isEnabled() ? 'It is on.' : 'It is off.';
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        return AutomationForm::toForm($this->automation());
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        $automation = $this->automation();

        try {
            return app(Automations::class)->update($this->actor(), $automation, $data['name'], AutomationForm::toInput($automation->collection, $data));
        } catch (ValidationException $e) {
            throw AutomationForm::errors($e, (array) $this->data);
        }
    }

    protected function getHeaderActions(): array
    {
        return [
            $this->switchAction(),
            Action::make('history')->icon('heroicon-o-clock')->color('gray')->url(fn () => AutomationResource::getUrl('runs', ['record' => $this->automation()])),
            Action::make('delete')
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->visible(fn () => Gate::allows('delete', $this->automation()))
                ->requiresConfirmation()
                ->modalDescription('Its history goes too, and what is not finished is not done.')
                ->action(function (): void {
                    app(Automations::class)->delete($this->actor(), $this->automation());
                    $this->redirect(AutomationResource::getUrl());
                }),
        ];
    }
}
