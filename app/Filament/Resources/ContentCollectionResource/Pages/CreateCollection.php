<?php

namespace App\Filament\Resources\ContentCollectionResource\Pages;

use App\Filament\Resources\ContentCollectionResource;
use App\Models\User;
use App\Services\Collections\Collections;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

class CreateCollection extends CreateRecord
{
    protected static string $resource = ContentCollectionResource::class;

    protected static bool $canCreateAnother = false;

    protected function handleRecordCreation(array $data): Model
    {
        /** @var User $user */
        $user = Auth::user();

        try {
            return app(Collections::class)->create($user, ContentCollectionResource::toInput($data));
        } catch (ValidationException $e) {
            throw CollectionErrors::forForm($e, (array) ($this->data['fields'] ?? []));
        }
    }

    protected function getRedirectUrl(): string
    {
        return ContentCollectionResource::getUrl('edit', ['record' => $this->getRecord()]);
    }
}
