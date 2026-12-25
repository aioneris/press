<?php

use App\Events\ImageUpdated;
use App\Listeners\DeleteOldImage;
use App\Support\ImpersonationSession;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use STS\FilamentImpersonate\Events\EnterImpersonation;
use STS\FilamentImpersonate\Events\LeaveImpersonation;
use STS\FilamentImpersonate\Facades\Impersonation;

test('starting and leaving an impersonation are each logged once', function () {
    $admin = cmsUser('admin');
    $member = cmsUser('author');
    Log::spy();

    event(new EnterImpersonation($admin, $member));
    event(new LeaveImpersonation($admin, $member));

    Log::shouldHaveReceived('info')->with('User impersonation started.', Mockery::any())->once();
    Log::shouldHaveReceived('info')->with('User impersonation stopped.', Mockery::any())->once();
});

test('each listener is registered once', function (string $event, string $listener) {
    $registered = collect(Event::getRawListeners()[$event] ?? [])
        ->filter(fn (mixed $entry) => is_string($entry) && str_starts_with($entry, $listener));

    expect($registered)->toHaveCount(1);
})->with([
    [EnterImpersonation::class, 'App\Listeners\LogImpersonationStarted'],
    [LeaveImpersonation::class, 'App\Listeners\LogImpersonationStopped'],
    [ImageUpdated::class, DeleteOldImage::class],
]);

test('leaving impersonation restores the admin even with a stale local member id', function () {
    $admin = cmsUser('admin');
    $member = cmsUser('user');
    $this->actingAs($admin);

    expect(Impersonation::enter($admin, $member))->toBeTrue();
    session()->put('impersonator_id', $member->id);
    expect(ImpersonationSession::impersonatorId())->toBe($admin->id);
    $this->assertAuthenticatedAs($member);

    $this->get('/impersonate/leave')->assertRedirect('/admin')
        ->assertSessionMissing('impersonated_by')->assertSessionMissing('impersonator_id');
    $this->assertAuthenticatedAs($admin);
});
