<?php

use App\Filament\Resources\RoleResource\Pages\CreateRole;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\RoleResource\Pages\ViewRole;
use App\Filament\Roles\RolePermissions;
use App\Models\Role;
use App\Models\User;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/*
 * The role form lists the permissions the app checks, grouped by area, with a
 * top-level "Select all".
 */

beforeEach(function () {
    $this->actingAs(cmsUser('admin'));
});

it('lists every CMS permission and none of Shield’s unused model permissions', function () {
    $names = RolePermissions::names();

    expect($names)->toContain(...array_keys(config('filament-shield.custom_permissions')))
        ->toContain('create_user', 'update_staff_role', 'impersonate_role', 'modify_settings_role')
        ->and(collect($names)->filter(fn ($name) => str_contains($name, ':')))->toBeEmpty()
        ->and($names)->toHaveCount(count(array_unique($names)));
});

it('creates a role with the permissions picked in each group', function () {
    Livewire::test(CreateRole::class)
        ->fillForm([
            'name' => 'Support',
            'permissions.pages' => ['view_any_page', 'review_page'],
            'permissions.website' => ['moderate_comments'],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $role = Role::findByName('support');

    expect($role->guard_name)->toBe('web')
        ->and($role->permissions->pluck('name')->sort()->values()->all())->toBe(['moderate_comments', 'review_page', 'view_any_page']);
});

it('shows a role’s permissions in their groups and saves changes', function () {
    $role = Role::findByName('author');

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->assertSchemaStateSet([
            'permissions.posts' => ['view_any_post', 'create_post', 'update_post'],
            'permissions.media' => ['view_any_media', 'create_media'],
            'permissions.pages' => [],
            'select_all' => false,
        ])
        ->fillForm(['permissions.media' => ['view_any_media']])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($role->fresh()->permissions->pluck('name')->sort()->values()->all())
        ->toBe(['create_post', 'update_post', 'view_any_media', 'view_any_post']);
});

it('gives a role everything with Select all, and clears it again', function () {
    $role = Role::create(['name' => 'helper', 'guard_name' => 'web']);

    $page = Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->set('data.select_all', true)
        ->assertSchemaStateSet(['permissions.users' => array_keys(RolePermissions::groups()['users']['permissions'])])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($role->fresh()->permissions->pluck('name')->sort()->values()->all())
        ->toBe(collect(RolePermissions::names())->sort()->values()->all());

    $page->set('data.select_all', false)->call('save');

    expect($role->fresh()->permissions)->toBeEmpty();
});

it('turns Select all on once every group is ticked', function () {
    $role = Role::create(['name' => 'helper', 'guard_name' => 'web']);
    $page = Livewire::test(EditRole::class, ['record' => $role->getKey()]);

    foreach (RolePermissions::groups() as $key => $group) {
        $page->set("data.permissions.{$key}", array_keys($group['permissions']));
    }

    $page->assertSchemaStateSet(['select_all' => true]);
});

it('keeps permissions the form does not list and refuses names it does not know', function () {
    $role = Role::create(['name' => 'helper', 'guard_name' => 'web']);
    $role->givePermissionTo(Permission::findOrCreate('legacy_export', 'web'));

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->set('data.permissions.pages', ['view_any_page', 'made_up_permission'])
        ->call('save')
        ->assertHasErrors('data.permissions.pages.1');

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->set('data.permissions.pages', ['view_any_page'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($role->fresh()->permissions->pluck('name')->sort()->values()->all())->toBe(['legacy_export', 'view_any_page'])
        ->and(Permission::query()->where('name', 'made_up_permission')->exists())->toBeFalse()
        ->and(RolePermissions::picked(['permissions' => ['pages' => ['made_up_permission', 'view_any_page']]])->all())->toBe(['view_any_page']);
});

it('stops someone who cannot manage role permissions from adding them', function () {
    $manager = User::factory()->create();
    $manager->givePermissionTo(Permission::findOrCreate('view_any_role', 'web'), Permission::findOrCreate('update_staff_role', 'web'));
    $this->actingAs($manager->fresh());

    $role = Role::create(['name' => 'helper', 'guard_name' => 'web']);

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->set('data.permissions.access', ['impersonate_role'])
        ->call('save')
        ->assertForbidden();

    expect($role->fresh()->permissions)->toBeEmpty();

    // Nor a permission the manager does not have.
    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->set('data.permissions.posts', ['publish_post'])
        ->call('save')
        ->assertForbidden();

    expect($role->fresh()->permissions)->toBeEmpty();

    // Those they have are theirs to give.
    $manager->givePermissionTo(Permission::findOrCreate('view_any_post', 'web'));
    $this->actingAs($manager->fresh());
    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->set('data.permissions.posts', ['view_any_post'])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($role->fresh()->permissions->pluck('name')->all())->toBe(['view_any_post']);
});

it('explains that the admin role passes every check and keeps its name', function () {
    $role = Role::findByName(User::superAdminRoleName());

    Livewire::test(ViewRole::class, ['record' => $role->getKey()])
        ->assertSee('Admins can do everything');

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->assertSee('Admins can do everything')
        ->assertFormFieldIsDisabled('name');
});
