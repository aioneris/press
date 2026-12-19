<?php

namespace App\Filament\Resources\ContentCollectionResource\Pages;

use App\Filament\Resources\ContentCollectionResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListCollections extends ListRecords
{
    protected static string $resource = ContentCollectionResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New collection')];
    }
}
