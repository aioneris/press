<?php

namespace App\Filament\Resources\RoleResource\Pages;

use App\Filament\Resources\RoleResource;
use App\Filament\Roles\RolePermissions;
use App\Helpers\RoleHelper;
use App\Models\User;
use Filament\Actions;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Arr;
use Illuminate\Support\Collection;
use Spatie\Permission\Models\Role;

/**
 * Edit a role: its name and the permissions picked in the grouped form.
 */
class EditRole extends EditRecord
{
    protected static string $resource = RoleResource::class;

    public Collection $permissions;

    public static function canAccess(array $parameters = []): bool
    {
        $user = auth()->user();
        $record = $parameters['record'] ?? null;

        if (! $record) {
            return false;
        }

        if (! $record instanceof Role) {
            $record = RoleResource::getModel()::find($record);
        }

        return $record ? $user?->can('update', $record) : false;
    }

    protected function getActions(): array
    {
        if (in_array(strtolower($this->record->name), [strtolower(User::superAdminRoleName()), 'user'], true)) {
            // Do not allow deleting
            return [];
        }

        return [
            Actions\DeleteAction::make()
                ->visible(
                    fn ($record) => ! in_array(strtolower($record->name), [strtolower(User::superAdminRoleName()), 'user'], true) &&
                        $record->users()->count() === 0
                ),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        /** @var Role $role */
        $role = $this->record;

        return [...$data, ...RolePermissions::fill($role)];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        /** @var Role $role */
        $role = $this->record;
        $this->permissions = RolePermissions::picked($data);

        // Checked before anything is saved, so a refused change leaves the role as it was.
        $before = $role->permissions->pluck('name');
        $roleOnly = fn (Collection $names) => $names->intersect(RolePermissions::names())->filter(fn (string $name) => str_ends_with($name, '_role'))->values();
        RoleHelper::assertCanSubmitRolePermissions($roleOnly($this->permissions), $roleOnly($before));

        RoleHelper::assertCanGive($this->permissions->diff($before));

        // A built-in role keeps its name, and the guard never changes.
        return RolePermissions::isFixed($role) ? [] : Arr::only($data, ['name']);
    }

    protected function afterSave(): void
    {
        /** @var Role $role */
        $role = $this->record;

        RolePermissions::save($role, $this->permissions, $role->permissions()->pluck('name'));
    }

    protected function beforeSave(): void
    {
        if (in_array($this->record->name, ['user'])) {
            abort(403, 'You are not allowed to edit this role.');
        }
    }
}
