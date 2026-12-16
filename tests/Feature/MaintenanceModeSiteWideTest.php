<?php

use App\Models\User;
use Spatie\Permission\Models\Permission;

beforeEach(function () {
    setSetting('features.maintenance_mode', 'true');
});

test('maintenance mode closes the public website', function () {
    $this->get('/')
        ->assertStatus(503)
        ->assertHeader('Retry-After', '600')
        ->assertSee('auth\/maintenance', escape: false);
});

test('maintenance mode closes the member area', function () {
    setSetting('features.member_accounts', 'true');

    $this->actingAs(User::factory()->create())->get('/dashboard')->assertStatus(503);
});

test('an Inertia visit during maintenance reloads the page to show the notice', function () {
    $this->get('/', ['X-Inertia' => 'true'])
        ->assertStatus(409)
        ->assertHeader('X-Inertia-Location', url('/'));
});

test('signing in, the admin and machine endpoints stay open', function (string $uri) {
    expect($this->get($uri)->getStatusCode())->not->toBe(503);
})->with([
    'sign in' => '/login',
    'admin' => '/admin',
    'admin pages' => '/admin/settings',
    'health check' => '/up',
]);

test('staff allowed to bypass maintenance see the website', function () {
    Permission::findOrCreate('by_pass_maintenance_role', 'web');
    $staff = User::factory()->create();
    $staff->givePermissionTo('by_pass_maintenance_role');

    $this->actingAs($staff)->get('/')->assertOk();
});

test('nothing is closed while maintenance mode is off', function () {
    setSetting('features.maintenance_mode', 'false');

    $this->get('/')->assertOk();
});
