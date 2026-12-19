<?php

use App\Filament\Resources\CustomerSubscriptionResource;
use App\Filament\Resources\RoleResource\Pages\CreateRole;
use App\Filament\Resources\RoleResource\Pages\EditRole;
use App\Filament\Resources\SubscriptionPlanResource\Pages\ListSubscriptionPlans;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Filament\Resources\UserResource\Pages\ListUsers;
use App\Filament\Widgets\BillingOverview;
use App\Helpers\RoleHelper;
use App\Models\AuditEvent;
use App\Models\CustomerSubscription;
use App\Models\Role;
use App\Models\SubscriptionPlan;
use App\Models\User;
use Filament\Facades\Filament;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

/*
 * What staff who are not super admins must never manage to do in the admin.
 */

/** @param list<string> $permissions */
function staffWith(array $permissions): User
{
    $role = Role::firstOrCreate(['name' => 'office', 'guard_name' => 'web']);
    $role->syncPermissions(array_map(fn ($name) => Permission::findOrCreate($name, 'web'), $permissions));
    $user = User::factory()->create();
    $user->assignRole($role);

    return $user->fresh();
}

beforeEach(function () {
    Filament::setCurrentPanel('admin');
    foreach (['admin', 'user'] as $name) {
        Role::firstOrCreate(['name' => $name, 'guard_name' => 'web']);
    }
});

test('a role cannot be given the name of a built-in one', function (string $name) {
    $this->actingAs(staffWith(['view_any_role', 'create_role', 'update_staff_role']));
    $role = Role::create(['name' => 'helper', 'guard_name' => 'web']);

    Livewire::test(EditRole::class, ['record' => $role->getKey()])
        ->set('data.name', $name)->set('data.guard_name', 'api')->call('save')->assertHasFormErrors(['name']);
    Livewire::test(CreateRole::class)
        ->set('data.name', $name)->set('data.guard_name', 'api')->call('create')->assertHasFormErrors(['name']);

    expect($role->fresh()->only('name', 'guard_name'))->toBe(['name' => 'helper', 'guard_name' => 'web'])
        ->and(Role::query()->where('name', 'admin')->count())->toBe(1);
})->with(['admin', 'ADMIN', ' Admin ', 'ádmin', "ad\u{200B}min", 'user']);

test('the guard sent by the browser is ignored', function () {
    $this->actingAs(staffWith(['view_any_role', 'create_role', 'update_staff_role']));

    Livewire::test(CreateRole::class)->set('data.name', ' Press Office ')->set('data.guard_name', 'api')->call('create')->assertHasNoFormErrors();

    expect(Role::query()->where('name', 'press office')->sole()->guard_name)->toBe('web');
});

test('a role named admin on another guard is not a super admin', function () {
    config(['auth.guards.api' => ['driver' => 'session', 'provider' => 'users']]);
    $user = User::factory()->create();
    $user->roles()->attach(Role::create(['name' => 'admin', 'guard_name' => 'api']));

    expect($user->fresh()->isSuperAdmin())->toBeFalse();
});

test('staff cannot give themselves a role with permissions they do not have', function () {
    $this->actingAs(staffWith(['view_any_role', 'update_staff_role', 'view_any_post']));

    $publisher = Role::create(['name' => 'publisher', 'guard_name' => 'web']);
    $publisher->givePermissionTo(Permission::findOrCreate('publish_post', 'web'));
    $reader = Role::create(['name' => 'reader', 'guard_name' => 'web']);
    $reader->givePermissionTo(Permission::findOrCreate('view_any_post', 'web'));

    expect(RoleHelper::canManageAssignments($publisher->fresh()))->toBeFalse()
        ->and(RoleHelper::canManageAssignments($reader->fresh()))->toBeTrue();
});

test('staff see and change no subscriptions, not even their own', function () {
    config()->set('billing.enabled', true);
    $this->actingAs($staff = staffWith(['view_any_user']));

    expect(CustomerSubscriptionResource::canAccess())->toBeFalse()
        ->and(BillingOverview::canView())->toBeFalse()
        ->and(CustomerSubscriptionResource::canEdit(new CustomerSubscription(['user_id' => $staff->id])))->toBeFalse();

    $this->get(CustomerSubscriptionResource::getUrl('index', panel: 'admin'))->assertForbidden();
});

test('staff cannot delete plans in bulk', function () {
    config()->set('billing.enabled', true);
    $plan = SubscriptionPlan::factory()->create();
    $this->actingAs(staffWith(['view_any_user']));

    Livewire::test(ListSubscriptionPlans::class)->assertTableBulkActionHidden('delete');
    expect($plan->fresh())->not->toBeNull();
});

test('bulk user actions leave staff accounts alone', function () {
    $this->actingAs(staffWith(['view_any_user', 'delete_user', 'delete_any_user', 'force_delete_user', 'force_delete_any_user', 'restore_user', 'restore_any_user', 'view_staff_role', 'view_user_role']));
    $member = cmsUser('user');
    $colleague = User::factory()->create();
    $colleague->assignRole('office');

    Livewire::test(ListUsers::class)->callTableBulkAction('delete', [$member, $colleague]);

    expect($member->fresh()->trashed())->toBeTrue()
        ->and($colleague->fresh()->trashed())->toBeFalse()
        ->and(AuditEvent::query()->where('action', 'user.deleted')->sole()->subject_id)->toEqual($member->id);
});

test('changes to accounts and roles are in the activity log, without what was typed', function () {
    $admin = cmsUser('admin');
    $this->actingAs($admin);
    $member = cmsUser('user');

    Livewire::test(EditUser::class, ['record' => $member->getKey()])
        ->fillForm(['name' => 'renamed', 'password' => 'a-new-Secret-99', 'password_confirmation' => 'a-new-Secret-99'])
        ->call('save')
        ->assertHasNoFormErrors();

    $event = AuditEvent::query()->where('action', 'user.updated')->latest('id')->firstOrFail();
    expect($event->actor_id)->toEqual($admin->id)
        ->and($event->properties['changed'])->toContain('name', 'password')
        ->and(json_encode($event->properties))->not->toContain('a-new-Secret-99');

    $role = Role::create(['name' => 'helper', 'guard_name' => 'web']);
    Livewire::test(EditRole::class, ['record' => $role->getKey()])->set('data.permissions.posts', ['view_any_post'])->call('save')->assertHasNoFormErrors();

    expect(AuditEvent::query()->where('action', 'role.updated')->latest('id')->firstOrFail()->properties)
        ->toMatchArray(['role' => 'helper', 'added' => ['view_any_post'], 'removed' => []]);
});
