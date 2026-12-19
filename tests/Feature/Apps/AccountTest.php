<?php

use App\Jobs\RebuildCollectionIndex;
use App\Models\AppRecord;
use App\Models\AppRole;
use App\Models\AuditEvent;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\Page;
use App\Models\User;
use App\Services\Apps\AccessRules;
use App\Services\Apps\AppRoles;
use App\Services\Apps\MemberData;
use App\Services\Apps\Records;
use App\Services\Collections\Collections;
use App\Support\Features;
use App\Support\ImpersonationSession;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    ['jobs' => $this->jobs, 'applications' => $this->applications] = jobBoard();
    $this->alice = appMember('employer');
    $this->carol = appMember('candidate');
    $this->job = publishJob($this->alice);
});

test('a member\'s account lists the pages they can open and the roles they can take', function () {
    foreach ([['employers', ['employer']], ['candidates', ['candidate']], ['everyone', []]] as [$slug, $roles]) {
        publishContent(Page::class, pageInput(['title' => ucfirst($slug), 'slug' => $slug, 'visibility' => 'signed_in', 'app_roles' => $roles]), cmsUser('administrator'));
    }

    $props = fn () => $this->get('/account')->assertOk()->viewData('page')['props'];
    $this->actingAs($this->carol);
    expect(array_column($props()['pages'], 'url'))->toBe(['/candidates', '/everyone'])
        ->and(array_column($props()['roles'], 'name'))->toBe(['Candidate'])
        ->and(array_column($props()['joinable'], 'name'))->toBe(['Employer'])
        ->and($props()['security'])->not->toBeNull();

    $employer = AppRole::query()->where('key', 'employer')->sole();
    $this->post("/account/roles/{$employer->getKey()}")->assertRedirect();
    expect(array_column($props()['pages'], 'url'))->toBe(['/candidates', '/employers', '/everyone']);
    $this->delete("/account/roles/{$employer->getKey()}")->assertRedirect();

    $employer->update(['joinable' => false]);
    $this->post("/account/roles/{$employer->getKey()}")->assertForbidden();
    expect($this->carol->appRoles()->pluck('key')->all())->toBe(['candidate']);

    auth()->logout();
    $this->get('/account')->assertRedirect('/login');
    $this->post("/account/roles/{$employer->getKey()}")->assertRedirect('/login');
});

test('roles given by staff need the permission, and are written down', function () {
    $roles = app(AppRoles::class);
    $employer = AppRole::query()->where('key', 'employer')->value('id');

    expect(fn () => $roles->assign(cmsUser('editor'), $this->carol, [$employer]))->toThrow(AuthorizationException::class);
    $roles->assign(cmsUser('administrator'), $this->carol, [$employer]);
    expect($this->carol->appRoles()->pluck('key')->all())->toBe(['employer'])
        ->and(AuditEvent::query()->where('action', 'app_roles.changed')->latest('id')->first()->properties)->toBe(['added' => ['employer'], 'removed' => ['candidate']]);
});

test('staff signed in as a member cannot change the account', function () {
    $this->withSession([ImpersonationSession::LOCAL_SESSION_KEY => 1])->actingAs($this->carol);
    $props = $this->get('/account')->assertOk()->viewData('page')['props'];

    expect($props['security'])->toBeNull()->and($props['can_delete'])->toBeFalse();
    $this->delete('/account', ['confirm' => 'password'])->assertForbidden();
});

test('closing an account deletes or keeps what each collection says', function () {
    $mine = applyFor($this->carol, $this->job);
    $other = applyFor($this->alice->fresh()->is($this->alice) ? appMember('candidate') : $this->carol, $this->job);
    $this->carol->forceFill(['password' => Hash::make('right-password')])->save();

    $this->actingAs($this->carol)->delete('/account', ['confirm' => 'wrong'])->assertSessionHasErrors('confirm');
    $this->delete('/account', ['confirm' => 'right-password'])->assertRedirect('/');
    $this->assertGuest();
    expect($this->carol->fresh()->trashed())->toBeTrue()->and(AppRecord::query()->pluck('id')->all())->toBe([$other->getKey()]);

    // Jobs stay on the website; the employer's roles are gone.
    $this->alice->delete();
    expect($this->job->fresh()->isLive())->toBeTrue()->and($this->alice->appRoles()->count())->toBe(0);
    expect($mine->fresh())->toBeNull();
});

test('records can outlive their member without the name', function () {
    $app = ['on_account_delete' => 'keep'] + $this->applications->app();
    app(Collections::class)->update(cmsUser('administrator'), $this->applications, ['name' => 'Applications', 'singular' => 'Application', 'fields' => $this->applications->fields(), 'app' => $app]);
    $record = applyFor($this->carol, $this->job);
    $this->carol->delete();

    expect($record->fresh()->user_id)->toBeNull();
});

test('a member\'s data can be exported and deleted whole', function () {
    $record = applyFor($this->carol, $this->job);
    $data = app(MemberData::class)->export($this->carol);
    expect($data['account']['email'])->toBe($this->carol->email)->and($data['records'][0]['id'])->toBe($record->getKey())->and($data['records'][0]['values']['name'])->toBe($this->carol->name)
        ->and(app(MemberData::class)->export($this->alice)['entries'][0]['title'])->toBe('Baker')
        ->and(json_encode($data))->not->toContain($this->alice->email);

    // The employer goes entirely: the job with them, and applications lose the link.
    app(MemberData::class)->erase($this->alice, all: true);
    expect(Entry::query()->withTrashed()->find($this->job->getKey()))->toBeNull()
        ->and($record->fresh()->values['job'])->toBeNull()
        ->and($this->alice->fresh())->not->toBeNull();
    $this->get('/jobs/baker')->assertNotFound();
});

test('what a link says happens when the other side is deleted', function (string $onDelete) {
    $admin = cmsUser('administrator');
    $make = fn (array $data) => app(Collections::class)->create($admin, $data + ['kind' => 'record', 'app' => ['access' => ['create' => ['members'], 'delete' => ['owner'], 'view' => ['owner']]]]);
    $trips = $make(['name' => 'Trips', 'singular' => 'Trip', 'key' => 'trips', 'fields' => [['key' => 'name', 'label' => 'Name', 'type' => 'text']]]);
    $seats = $make(['name' => 'Seats', 'singular' => 'Seat', 'key' => 'seats', 'fields' => [['key' => 'trip', 'label' => 'Trip', 'type' => 'relationship', 'target' => 'trips', 'on_delete' => $onDelete]]]);
    $records = app(Records::class);
    $trip = $records->create($this->carol, $trips, ['name' => 'Lagos']);
    $seat = $records->create($this->carol, $seats, ['trip' => [$trip->getKey()]]);

    if ($onDelete === 'block') {
        expect(fn () => $records->delete($this->carol, $trip))->toThrow(ValidationException::class)->and($trip->fresh())->not->toBeNull();
    } else {
        $records->delete($this->carol, $trip);
        expect($onDelete === 'clear' ? $seat->fresh()->values['trip'] : $seat->fresh())->toBeNull();
    }

    expect(fn () => app(Collections::class)->delete($admin, $trips))->toThrow(ValidationException::class);
    app(Collections::class)->delete($admin, $seats);
    app(Collections::class)->delete($admin, $trips);
    expect(ContentCollection::query()->whereIn('key', ['trips', 'seats'])->count())->toBe(0);
})->with(['clear', 'block', 'delete']);

test('closing registration keeps strangers out and members in', function () {
    setSetting(Features::REGISTRATION, 'false');
    publishContent(Page::class, pageInput(['slug' => 'apply', 'blocks' => [['type' => 'record_form', 'data' => ['collection' => 'applications']]]]), cmsUser('administrator'));

    // Signing in stays possible, opening an account is not.
    expect($this->get('/apply')->assertOk()->inertiaProps('page.blocks.0.data.notice.link.url'))->toBe('/app-data/sign-in?to=%2Fapply');
    $this->get('/app-data/sign-in?to=/apply')->assertRedirect('/login');
    $this->post('/register', ['name' => 'New', 'email' => 'new@example.test', 'password' => 'Long-enough-1!', 'password_confirmation' => 'Long-enough-1!', 'terms' => true]);
    expect(User::query()->where('email', 'new@example.test')->exists())->toBeFalse();

    $this->actingAs($this->carol)->get('/apply')->assertOk();
    expect($this->get('/apply')->inertiaProps('page.blocks.0.data.form.fields'))->not->toBeEmpty();
});

test('deleted entries leave the search, and entries by staff stay', function () {
    $delete = fn () => app(Collections::class)->update(cmsUser('administrator'), $this->jobs->fresh(), ['name' => 'Jobs', 'singular' => 'Job', 'path' => 'jobs', 'fields' => $this->jobs->fields(), 'app' => ['on_account_delete' => 'delete'] + $this->jobs->app()]);
    $delete();
    $staff = cmsUser('editor');
    $byStaff = publishJob($staff, 'Plumber');
    $inSearch = fn (Entry $entry) => DB::table('search_documents')->where('content_type', 'entry')->where('content_id', $entry->getKey())->exists();
    expect($inSearch($this->job))->toBeTrue();

    $this->alice->delete();
    expect(Entry::query()->withTrashed()->find($this->job->getKey()))->toBeNull()->and($inSearch($this->job))->toBeFalse();
    $staff->delete();
    expect($byStaff->fresh()->isLive())->toBeTrue()->and($inSearch($byStaff))->toBeTrue();
});

test('hiding a field hides it in names and search at once', function () {
    Queue::fake();
    $record = applyFor($this->carol, $this->job, ['name' => 'Hidden Name']);
    AppRecord::query()->toBase()->insert(array_map(fn (int $n) => ['collection_id' => $record->collection_id, 'values' => '{}', 'label' => "R{$n}", 'search_text' => "r{$n}"], range(1, 201)));
    $fields = array_map(fn (array $field) => $field['key'] === 'name' ? ['see' => ['owner'], 'searchable' => false] + $field : $field, $this->applications->fields());
    app(Collections::class)->update(cmsUser('administrator'), $this->applications, ['name' => 'Applications', 'singular' => 'Application', 'fields' => $fields, 'app' => ['title_field' => null] + $this->applications->app()]);

    Queue::assertPushed(RebuildCollectionIndex::class);
    expect($record->fresh()->name())->toBe('Application '.$record->getKey())->and($record->fresh()->search_text)->toBe('');
});

test('a closed record is reopened by staff, or by a button that names its status', function () {
    $app = $this->applications->app();
    $again = fn (array $from) => app(Collections::class)->update(cmsUser('administrator'), $this->applications->fresh(), ['name' => 'Applications', 'singular' => 'Application', 'fields' => $this->applications->fields(), 'app' => ['moves' => [...$app['moves'], ['key' => 'again', 'label' => 'Send again', 'from' => $from, 'to' => 'received', 'by' => ['owner']]]] + $app]);
    $again([]);
    $record = applyFor($this->carol, $this->job);
    $record->forceFill(['status' => 'rejected'])->save();
    $moves = fn (User $user) => array_column(app(Records::class)->moves($user, $record->fresh()), 'key');

    expect($moves($this->carol))->toBe([])->and($moves(cmsUser('administrator')))->toContain('again');
    $again(['rejected']);
    expect($moves($this->carol))->toBe(['again']);
});

test('a new role never takes the place of a deleted one', function () {
    $employer = AppRole::query()->where('key', 'employer')->sole();
    $employer->delete();
    expect($this->alice->appRoles()->count())->toBe(0);

    $new = AppRole::query()->create(['name' => 'Employer', 'joinable' => true]);
    app(AppRoles::class)->join($this->alice, $new);
    expect($new->key)->toBe('employer_2')->and(app(AccessRules::class)->canCreate($this->alice, $this->jobs))->toBeFalse();
});
