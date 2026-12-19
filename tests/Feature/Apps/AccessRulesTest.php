<?php

use App\Models\AppRecord;
use App\Models\AppRole;
use App\Models\Entry;
use App\Models\User;
use App\Services\Apps\AccessRules;
use App\Services\Apps\RecordQuery;
use App\Services\Apps\Records;
use App\Services\Collections\Collections;
use App\Services\Content\ContentDraftService;
use App\Services\Content\Exceptions\ContentConflictException;
use App\Support\Features;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    ['jobs' => $this->jobs, 'applications' => $this->applications] = jobBoard();
    $this->records = app(Records::class);
    $this->alice = appMember('employer');
    $this->bob = appMember('employer');
    $this->carol = appMember('candidate');
    $this->dave = appMember('candidate');
    $this->aliceJob = publishJob($this->alice);
    $this->bobJob = publishJob($this->bob, 'Driver');
    $this->toAlice = applyFor($this->carol, $this->aliceJob);
    $this->toBob = applyFor($this->dave, $this->bobJob);
});

/**
 * @return list<int>
 */
function visibleTo(?User $viewer, array $options = []): array
{
    return collect(app(RecordQuery::class)->paginate(test()->applications, $viewer, $options)->items())->map->getKey()->sort()->values()->all();
}

test('people see their own applications and those for their jobs, in lists, counts and single records', function () {
    $query = app(RecordQuery::class);

    foreach ([[$this->alice, $this->toAlice, $this->toBob], [$this->bob, $this->toBob, $this->toAlice], [$this->carol, $this->toAlice, $this->toBob], [$this->dave, $this->toBob, $this->toAlice]] as [$person, $theirs, $other]) {
        $page = $query->paginate($this->applications, $person);

        expect(visibleTo($person))->toBe([$theirs->getKey()])
            ->and($page->total())->toBe(1)
            ->and($query->find($this->applications, $person, $theirs->getKey()))->not->toBeNull()
            ->and($query->find($this->applications, $person, $other->getKey()))->toBeNull()
            ->and(app(AccessRules::class)->allows($person, $other, 'view'))->toBeFalse();
    }

    expect(visibleTo(null))->toBe([])
        ->and(visibleTo(appMember()))->toBe([])
        ->and(visibleTo(cmsUser('administrator')))->toHaveCount(2)
        ->and(visibleTo(cmsUser('editor')))->toBe([]);
});

test('search and status filters never reach past the access rules', function () {
    expect(visibleTo($this->alice, ['search' => mb_strtolower($this->dave->name)]))->toBe([])
        ->and(visibleTo($this->bob, ['search' => mb_strtolower($this->dave->name)]))->toBe([$this->toBob->getKey()])
        ->and(visibleTo($this->alice, ['status' => 'received']))->toBe([$this->toAlice->getKey()])
        ->and(visibleTo($this->alice, ['mine' => true]))->toBe([])
        ->and(visibleTo($this->carol, ['linked' => ['type' => 'entry', 'id' => $this->bobJob->getKey()]]))->toBe([]);
});

test('only the owner and the employer can change an application', function () {
    $this->records->update($this->carol, $this->toAlice, ['name' => 'Carol C.'], [], 0);
    expect($this->toAlice->fresh()->values['name'])->toBe('Carol C.');

    foreach ([$this->dave, $this->bob, appMember(), appMember('employer', 'candidate')] as $stranger) {
        expect(fn () => $this->records->update($stranger, $this->toAlice->fresh(), ['name' => 'Hacked'], [], 1))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->records->delete($stranger, $this->toAlice->fresh()))->toThrow(AuthorizationException::class)
            ->and(fn () => $this->records->move($stranger, $this->toAlice->fresh(), 'shortlist', 1))->toThrow(AuthorizationException::class);
    }

    expect($this->toAlice->fresh()->values['name'])->toBe('Carol C.');
});

test('fields have rules of their own', function () {
    // The candidate neither sees nor sets the score; the private note is nobody's but staff's.
    expect($this->records->readable($this->carol, $this->applications, $this->toAlice))->not->toHaveKeys(['score', 'office_note'])
        ->and($this->records->readable($this->alice, $this->applications, $this->toAlice))->toHaveKey('score')->not->toHaveKey('office_note')
        ->and(fn () => $this->records->update($this->carol, $this->toAlice, ['score' => 10], [], 0))->toThrow(ValidationException::class)
        ->and(fn () => $this->records->update($this->alice, $this->toAlice, ['office_note' => 'x'], [], 0))->toThrow(ValidationException::class);

    $this->records->update($this->alice, $this->toAlice, ['score' => 7], [], 0);
    expect($this->toAlice->fresh()->values['score'])->toBe(7);

    // Changing something else leaves what the candidate cannot see alone.
    $this->records->update($this->carol, $this->toAlice->fresh(), ['name' => 'Carol'], [], 1);
    expect($this->toAlice->fresh()->values['score'])->toBe(7);
});

test('a field with rules of its own cannot be searched, filtered or sorted by', function () {
    $score = $this->applications->fresh()->fields()[4];

    expect([$score['searchable'], $score['filterable'], $score['sortable']])->toBe([false, false, false]);
});

test('applying needs the role, and a job that can be seen', function () {
    $input = fn (array $ids) => ['job' => $ids, 'name' => 'Eve'];
    $draft = app(ContentDraftService::class)->create(cmsUser('editor'), Entry::class, entryInput($this->jobs, 'Secret', ['city' => 'Abuja']));

    expect(fn () => $this->records->create($this->alice, $this->applications, $input([$this->aliceJob->getKey()])))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->records->create(null, $this->applications, $input([$this->aliceJob->getKey()])))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->records->create($this->carol, $this->applications, $input([999])))->toThrow(ValidationException::class)
        ->and(fn () => $this->records->create($this->carol, $this->applications, $input([$draft->getKey()])))->toThrow(ValidationException::class)
        ->and(fn () => $this->records->create($this->carol, $this->applications, ['job' => null, 'name' => 'Eve']))->toThrow(ValidationException::class);
});

test('linking to your own job does not open somebody else\'s application', function () {
    // Carol also becomes an employer and points her own application elsewhere: still only hers.
    $this->carol->appRoles()->attach(AppRole::query()->where('key', 'employer')->value('id'));
    $carolJob = publishJob($this->carol, 'Cook');
    $own = applyFor($this->carol, $carolJob);

    expect(visibleTo($this->carol))->toBe([$this->toAlice->getKey(), $own->getKey()]);
});

test('statuses move only along the moves a person may make', function () {
    $moves = fn (User $user) => array_column($this->records->moves($user, $this->toAlice->fresh()), 'key');
    expect($moves($this->alice))->toBe(['shortlist', 'reject'])->and($moves($this->carol))->toBe([])->and($moves($this->bob))->toBe([]);

    $this->records->move($this->alice, $this->toAlice, 'shortlist', 0);
    expect($this->toAlice->fresh()->status)->toBe('shortlisted')->and($moves($this->alice))->toBe(['reject']);

    $this->records->move($this->alice, $this->toAlice->fresh(), 'reject', 1);

    // A closed status: the candidate can look, and change nothing.
    expect(visibleTo($this->carol))->toBe([$this->toAlice->getKey()])
        ->and(fn () => $this->records->update($this->carol, $this->toAlice->fresh(), ['name' => 'X'], [], 2))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->records->delete($this->carol, $this->toAlice->fresh()))->toThrow(AuthorizationException::class)
        ->and($this->toAlice->events()->pluck('event')->all())->toBe(['created', 'moved', 'moved']);
});

test('simultaneous changes never overwrite each other', function () {
    $mine = AppRecord::query()->find($this->toAlice->getKey());
    $theirs = AppRecord::query()->find($this->toAlice->getKey());
    $this->records->update($this->carol, $mine, ['name' => 'First'], [], 0);

    expect(fn () => $this->records->update($this->carol, $theirs, ['name' => 'Second'], [], 0))->toThrow(ContentConflictException::class)
        ->and(fn () => $this->records->move($this->alice, $theirs, 'shortlist', 0))->toThrow(ContentConflictException::class)
        ->and($this->toAlice->fresh()->values['name'])->toBe('First');
});

test('unconfirmed and waiting accounts count as guests', function () {
    setSetting(Features::EMAIL_VERIFICATION, 'true');
    $this->markMailDeliveryTested();
    $this->carol->forceFill(['email_verified_at' => null])->save();
    expect(visibleTo($this->carol->fresh()))->toBe([]);

    $this->dave->forceFill(['waitlisted_at' => now()])->save();
    expect(visibleTo($this->dave->fresh()))->toBe([]);
});

test('everything closes when apps are switched off', function () {
    setSetting(Features::APPS, 'false');

    expect(visibleTo($this->carol))->toBe([])
        ->and(app(AccessRules::class)->canCreate($this->carol, $this->applications))->toBeFalse()
        ->and(app(AccessRules::class)->allowsEntry($this->alice, $this->aliceJob, 'update'))->toBeFalse();
});

test('a collection without rules is for staff only', function () {
    $secret = app(Collections::class)->create(cmsUser('administrator'), ['name' => 'Secrets', 'singular' => 'Secret', 'kind' => 'record', 'fields' => [['label' => 'Text', 'type' => 'text']]]);

    expect(fn () => $this->records->create($this->alice, $secret, ['text' => 'x']))->toThrow(AuthorizationException::class);
    $record = $this->records->create(cmsUser('administrator'), $secret, ['text' => 'x'], panel: true, owner: $this->alice);
    expect(app(RecordQuery::class)->find($secret, $this->alice, $record->getKey()))->toBeNull();
});

test('a rule for a role that is gone matches nobody', function () {
    AppRole::query()->where('key', 'candidate')->delete();

    expect(app(AccessRules::class)->canCreate($this->carol->fresh(), $this->applications))->toBeFalse();
});

test('deleting a record takes its files, links and history with it', function () {
    $id = $this->toAlice->getKey();
    $this->records->delete($this->carol, $this->toAlice);

    $this->assertDatabaseMissing('app_records', ['id' => $id]);
    $this->assertDatabaseMissing('collection_links', ['source_type' => 'record', 'source_id' => $id]);
    $this->assertDatabaseMissing('app_record_events', ['record_id' => $id]);
});
