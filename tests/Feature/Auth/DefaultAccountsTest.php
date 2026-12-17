<?php

use App\Filament\Pages\Auth\EditProfile;
use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Livewire\Livewire;

function defaultAccountsMigration(): object
{
    return require database_path('migrations/2026_12_09_200002_rebrand_default_accounts.php');
}

function pressbycDomainMigration(): object
{
    return require database_path('migrations/2026_12_14_000001_move_defaults_to_pressbyc_domain.php');
}

function starterAccount(string $name): User
{
    return User::where('email', "{$name}@pressbyc.com")->firstOrFail();
}

function verifiedMember(): User
{
    $member = starterAccount('user1');
    $member->markEmailAsVerified();

    return $member->fresh();
}

function runningInProduction(): void
{
    app()->detectEnvironment(fn () => 'production');
}

test('the starter accounts move to the Press by C domain and are flagged', function () {
    expect(User::where('email', 'like', '%@saasphp.com')->exists())->toBeFalse()
        ->and(starterAccount('demo')->must_change_password)->toBeTrue()
        ->and(starterAccount('demo')->isSuperAdmin())->toBeTrue()
        ->and(Hash::check('password', starterAccount('demo')->password))->toBeTrue()
        ->and(starterAccount('user1')->must_change_password)->toBeTrue();
});

test('accounts whose password was already changed are not flagged', function () {
    pressbycDomainMigration()->down();
    defaultAccountsMigration()->down();
    DB::table('users')->where('email', 'admin@saasphp.com')->update(['password' => Hash::make('a-better-secret')]);

    defaultAccountsMigration()->up();
    pressbycDomainMigration()->up();

    expect(starterAccount('demo')->must_change_password)->toBeFalse()
        ->and(starterAccount('user1')->must_change_password)->toBeTrue();
});

test('the starter accounts move from pressbyc.com to pressbyc.com', function () {
    pressbycDomainMigration()->down();

    expect(User::where('email', 'like', '%@pressbyc.com')->exists())->toBeFalse()
        ->and(User::where('email', 'demo@pressbyc.com')->exists())->toBeTrue();

    pressbycDomainMigration()->up();

    expect(User::where('email', 'like', '%@pressbyc.com')->exists())->toBeFalse()
        ->and(starterAccount('demo')->isSuperAdmin())->toBeTrue()
        ->and(starterAccount('user2')->exists)->toBeTrue();
});

test('the starter password works immediately outside production', function () {
    $this->actingAs(starterAccount('demo'))->get('/admin')->assertOk();
    $this->actingAs(verifiedMember())->get(route('dashboard'))->assertOk();
});

test('in production a flagged admin is sent to the admin profile page', function () {
    runningInProduction();

    $this->actingAs(starterAccount('demo'))
        ->get('/admin')
        ->assertRedirect(route('filament.admin.auth.profile'));

    $this->actingAs(starterAccount('demo'))
        ->get(route('filament.admin.auth.profile'))
        ->assertOk();
});

test('in production a flagged member is sent to the password settings page', function () {
    runningInProduction();

    $this->actingAs(verifiedMember())
        ->get(route('dashboard'))
        ->assertRedirect(route('settings.password.edit'))
        ->assertSessionHas('status', __('message.must_change_password'));

    $this->actingAs(verifiedMember())
        ->get(route('settings.password.edit'))
        ->assertOk();
});

test('a member clears the requirement by choosing a new password', function () {
    runningInProduction();
    $this->withoutMiddleware(PreventRequestForgery::class); // production mode turns CSRF checks on
    $member = verifiedMember();

    $this->actingAs($member)
        ->from(route('settings.password.edit'))
        ->put(route('settings.password.update'), [
            'current_password' => 'password',
            'password' => 'a-much-better-secret',
            'password_confirmation' => 'a-much-better-secret',
        ])
        ->assertSessionHasNoErrors();

    expect($member->fresh()->must_change_password)->toBeFalse();

    $this->actingAs($member->fresh())->get(route('dashboard'))->assertOk();
});

test('a member cannot keep the starter password', function () {
    runningInProduction();
    $this->withoutMiddleware(PreventRequestForgery::class);

    $this->actingAs(verifiedMember())
        ->from(route('settings.password.edit'))
        ->put(route('settings.password.update'), [
            'current_password' => 'password',
            'password' => 'password',
            'password_confirmation' => 'password',
        ])
        ->assertSessionHasErrors('password');

    expect(verifiedMember()->must_change_password)->toBeTrue();
});

test('an admin clears the requirement from the profile page', function () {
    $admin = starterAccount('demo');
    $this->actingAs($admin);
    Filament::setCurrentPanel('admin');

    Livewire::test(EditProfile::class)
        ->fillForm([
            'password' => 'password',
            'passwordConfirmation' => 'password',
            'currentPassword' => 'password',
        ])
        ->call('save')
        ->assertHasFormErrors(['password']);

    expect($admin->fresh()->must_change_password)->toBeTrue();

    Livewire::test(EditProfile::class)
        ->fillForm([
            'password' => 'a-much-better-secret',
            'passwordConfirmation' => 'a-much-better-secret',
            'currentPassword' => 'password',
        ])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($admin->fresh()->must_change_password)->toBeFalse()
        ->and(Hash::check('a-much-better-secret', $admin->fresh()->password))->toBeTrue();
});
