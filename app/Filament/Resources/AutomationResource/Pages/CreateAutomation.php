<?php

namespace App\Filament\Resources\AutomationResource\Pages;

use App\Filament\Resources\AutomationResource;
use App\Filament\Resources\AutomationResource\AutomationForm;
use App\Models\ContentCollection;
use App\Models\User;
use App\Services\Automations\Automations;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateAutomation extends CreateRecord
{
    protected static string $resource = AutomationResource::class;

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $user */
        $user = Auth::user();
        $collection = ContentCollection::query()->with('schema')->findOrFail($data['collection_id']);

        try {
            return app(Automations::class)->create($user, $data['name'], $collection, AutomationForm::toInput($collection, $data));
        } catch (ValidationException $e) {
            throw AutomationForm::errors($e, (array) $this->data);
        }
    }

    protected function getCreatedNotificationTitle(): ?string
    {
        return 'Saved. Switch it on when you are ready.';
    }

    protected function getRedirectUrl(): string
    {
        return AutomationResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
