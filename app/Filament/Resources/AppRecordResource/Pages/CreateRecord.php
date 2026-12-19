<?php

namespace App\Filament\Resources\AppRecordResource\Pages;

use App\Filament\Resources\AppRecordResource;
use App\Filament\Resources\EntryResource\Pages\ChoosesCollection;
use App\Models\User;
use App\Services\Apps\Records;
use Filament\Resources\Pages\CreateRecord as FilamentCreateRecord;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class CreateRecord extends FilamentCreateRecord
{
    use ChoosesCollection;
    use SavesRecords;

    protected static string $resource = AppRecordResource::class;

    protected static bool $canCreateAnother = false;

    public function getTitle(): string|Htmlable
    {
        return 'New '.mb_strtolower($this->collection()->singular);
    }

    protected function handleRecordCreation(array $data): Model
    {
        [$values, $uploads] = $this->toInput($this->collection(), $data, []);
        $owner = Gate::allows('viewAny', User::class) ? User::query()->find($data['owner_id'] ?? null) : null;

        try {
            return app(Records::class)->create($this->actor(), $this->collection(), $values, $uploads, panel: true, owner: $owner);
        } catch (ValidationException $e) {
            throw $this->forForm($e);
        }
    }
}
