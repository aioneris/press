<?php

namespace App\Filament\Resources\AppRoleResource\Pages;

use App\Filament\Resources\AppRoleResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;

class ManageAppRoles extends ManageRecords
{
    protected static string $resource = AppRoleResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->label('New app role')];
    }
}
