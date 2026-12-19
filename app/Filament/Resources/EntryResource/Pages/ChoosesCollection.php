<?php

namespace App\Filament\Resources\EntryResource\Pages;

use App\Filament\Resources\AppRecordResource;
use App\Models\ContentCollection;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Url;

/**
 * Pages that work on one collection, named in the address. Without one
 * they use the first.
 */
trait ChoosesCollection
{
    #[Locked]
    #[Url(as: 'collection')]
    public ?string $collectionKey = null;

    private ?ContentCollection $chosen = null;

    public function collection(): ContentCollection
    {
        $kind = static::getResource() === AppRecordResource::class ? ContentCollection::KIND_RECORD : ContentCollection::KIND_CONTENT;

        return $this->chosen ??= ContentCollection::query()->with('schema')->where('kind', $kind)
            ->when($this->collectionKey, fn ($query, string $key) => $query->where('key', $key))
            ->orderBy('name')->firstOrFail();
    }
}
