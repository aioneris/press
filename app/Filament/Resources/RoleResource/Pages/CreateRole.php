<?php

namespace App\Filament\Resources\RoleResource\Pages;

use App\Filament\Resources\RoleResource;
use App\Filament\Roles\RolePermissions;
use App\Helpers\RoleHelper;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;

/**
 * Create a role and give it the permissions picked in the grouped form.
 */
class CreateRole extends CreateRecord
{
    protected static string $resource = RoleResource::class;

    public Collection $permissions;

    public static function canAccess(array $parameters = []): bool
    {
        // Through the policy, so super admins (Gate::before) can create roles too.
        return auth()->user()?->can('create', RoleResource::getModel()) ?? false;
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $this->permissions = RolePermissions::picked($data);

        // Checked before the role exists, so nothing is saved when refused.
        RoleHelper::assertCanSubmitRolePermissions($this->permissions->filter(fn (string $name) => str_ends_with($name, '_role'))->values());

        RoleHelper::assertCanGive($this->permissions);

        // The guard shown on the form is the browser's to change, so it is not read.
        return ['name' => $data['name'], 'guard_name' => 'web'];
    }

    protected function afterCreate(): void
    {
        /** @var Role $role */
        $role = $this->record;

        RolePermissions::save($role, $this->permissions);
    }
}
