<?php

namespace App\Filament\Resources\EntryResource\Pages;

use App\Filament\Content\Concerns\CreatesContent;
use App\Filament\Resources\EntryResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Contracts\Support\Htmlable;

class CreateEntry extends CreateRecord
{
    use ChoosesCollection;
    use CreatesContent;

    protected static string $resource = EntryResource::class;

    protected static bool $canCreateAnother = false;

    public function getTitle(): string|Htmlable
    {
        return 'New '.mb_strtolower($this->collection()->singular);
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return ['collection_id' => $this->collection()->getKey()] + $data;
    }
}
