<?php

namespace App\Filament\Resources\EntryResource\Pages;

use App\Filament\Resources\ContentCollectionResource;
use App\Filament\Resources\EntryResource;
use Filament\Actions\Action;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;

class ListEntries extends ListRecords
{
    use ChoosesCollection;

    protected static string $resource = EntryResource::class;

    public function getTitle(): string|Htmlable
    {
        return $this->collection()->name;
    }

    public function getSubheading(): ?string
    {
        return $this->collection()->description;
    }

    protected function getTableQuery(): Builder
    {
        return EntryResource::getEloquentQuery()->where('collection_id', $this->collection()->getKey());
    }

    protected function getHeaderActions(): array
    {
        $collection = $this->collection();

        return [
            Action::make('fields')
                ->label('Fields and layout')
                ->icon('heroicon-o-cog-6-tooth')
                ->color('gray')
                ->visible(fn () => Gate::allows('update', $collection))
                ->url(ContentCollectionResource::getUrl('edit', ['record' => $collection])),
            CreateAction::make()
                ->label('New '.mb_strtolower($collection->singular))
                ->url(EntryResource::getUrl('create', ['collection' => $collection->key])),
        ];
    }
}
