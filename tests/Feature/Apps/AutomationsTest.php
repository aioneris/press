<?php

use App\Enums\ContentVisibility;
use App\Jobs\ProcessAppEvent;
use App\Jobs\RunAutomation;
use App\Models\AppEvent;
use App\Models\AppNotification;
use App\Models\AppRecord;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Models\AutomationStep;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\Page;
use App\Models\User;
use App\Notifications\AutomationEmail;
use App\Services\Apps\MemberData;
use App\Services\Apps\MemberEntries;
use App\Services\Apps\Records;
use App\Services\Automations\Automations;
use App\Services\Automations\Outbox;
use App\Services\Automations\Runner;
use App\Services\Collections\Collections;
use App\Services\Content\ContentPublisher;
use App\Support\Features;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Notifications\Dispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/*
| What the app does by itself: the right people hear the right things,
| once, whatever happens to the worker, and nothing runs in circles.
*/

beforeEach(function () {
    Notification::fake();
    Storage::fake(config('cms.media.private_disk'));
    ['jobs' => $this->jobs, 'applications' => $this->applications] = jobBoard();
    $this->admin = cmsUser('administrator');
    $this->alice = appMember('employer');
    $this->carol = appMember('candidate');
    $this->job = publishJob($this->alice);
    $this->make = function (ContentCollection $collection, array $trigger, array $actions, array $conditions = [], bool $on = true): Automation {
        $automation = app(Automations::class)->create($this->admin, 'Test', $collection, ['trigger' => $trigger, 'conditions' => $conditions, 'actions' => $actions]);
        $on && app(Automations::class)->switchOn($this->admin, $automation);

        return $automation;
    };
    $this->email = fn (array $to, string $message = 'Hello', array $more = []) => ['type' => 'email', 'to' => $to, 'subject' => 'News', 'message' => $message, ...$more];
    $this->notify = fn (array $to, string $message = 'Hello') => ['type' => 'notify', 'to' => $to, 'message' => $message];
    $this->move = fn (AppRecord $record, string $key, ?User $by = null) => app(Records::class)->move($by ?? $this->alice, $record->fresh(), $key, $record->fresh()->lock_version);
    $this->status = fn (string $status) => ['type' => 'status', 'status' => $status];
    $this->changed = fn (string ...$to) => ['type' => 'status_changed', 'to' => $to];
});

test('a new application tells the employer, the candidate and staff what each may read', function () {
    $page = publishContent(Page::class, pageInput(['title' => 'Mine', 'slug' => 'mine', 'visibility' => ContentVisibility::SignedIn->value]));
    ($this->make)($this->applications, ['type' => 'created'], [
        ($this->email)(['owner', 'linked:job', "staff:{$this->admin->getKey()}"], "{{recipient_name}}: {{name}} for {{job}}, score {{score|hidden}}\n{{item_status}} {{site_name}}", ['subject' => "From {{name}}\r\nBcc: x", 'page_id' => $page->getKey()]),
        ($this->notify)(['owner'], 'We have it, {{name}}.'),
    ]);
    // A member's form cannot fill in the score; staff did here.
    $record = app(Records::class)->create($this->admin, $this->applications, ['job' => [$this->job->getKey()], 'name' => "Carol\n<b>C</b>", 'score' => 7], panel: true, owner: $this->carol);

    Notification::assertSentToTimes($this->carol, AutomationEmail::class, 1);
    Notification::assertSentTo($this->carol, AutomationEmail::class, fn (AutomationEmail $mail) => str_contains($mail->message, 'for Baker, score hidden')
        && str_contains($mail->message, 'Received') && $mail->subject === 'From Carol <b>C</b> Bcc: x' && $mail->url === url("/mine?applications={$record->getKey()}")
        && str_contains((string) $mail->toMail($this->carol)->render(), '&lt;b&gt;C&lt;/b&gt;'));
    Notification::assertSentTo($this->alice, AutomationEmail::class, fn (AutomationEmail $mail) => str_contains($mail->message, "{$this->alice->name}: ") && str_contains($mail->message, 'score 7'));
    Notification::assertSentTo($this->admin, AutomationEmail::class, fn (AutomationEmail $mail) => str_contains((string) $mail->url, "/records/{$record->getKey()}/edit"));
    Notification::assertCount(3);

    expect(AppNotification::query()->sole())->user_id->toBe($this->carol->getKey())->text->toContain('We have it, Carol')
        ->and(AutomationRun::query()->sole()->status)->toBe(AutomationRun::DONE)->and(AppNotification::unread($this->carol))->toBe(1);

    // It goes with what it is about.
    app(Records::class)->delete($this->carol, $record->fresh());
    expect(AppNotification::query()->count())->toBe(0);
});

test('nobody is told what they cannot open, and closed or unconfirmed accounts get nothing', function () {
    $app = $this->applications->app();
    $app['access']['view'] = ['linked:job'];
    app(Collections::class)->update($this->admin, $this->applications, ['name' => 'Applications', 'singular' => 'Application', 'fields' => $this->applications->fields(), 'app' => $app]);
    ($this->make)($this->applications->fresh(), ['type' => 'created'], [($this->notify)(['owner'], '{{title}} {{name|-}} {{item_status|-}}')]);
    $record = applyFor($this->carol, $this->job);
    expect(AppNotification::query()->sole()->text)->toBe('Application - -');

    $this->alice->delete();
    ($this->make)($this->applications->fresh(), ['type' => 'status_changed'], [($this->email)(['linked:job'])]);
    app(Records::class)->move($this->admin, $record->fresh(), 'shortlist', $record->fresh()->lock_version, panel: true);
    Notification::assertNothingSent();
    expect(AutomationStep::query()->where('action', 'email')->sole())->status->toBe(AutomationStep::SKIPPED)->note->toContain('nobody');
});

test('a status change runs only what fits it', function () {
    $tell = fn (string $text) => [($this->notify)(['owner'], $text)];
    ($this->make)($this->applications, ($this->changed)('shortlisted'), $tell('on the list'));
    ($this->make)($this->applications, ($this->changed)('rejected'), $tell('no luck'), [['field' => 'name', 'op' => 'is', 'value' => 'somebody else']]);
    ($this->make)($this->applications, ['type' => 'status_changed', 'from' => ['shortlisted'], 'to' => []], $tell('moved on'), [['field' => '@status', 'op' => 'is_not', 'value' => 'received'], ['field' => 'score', 'op' => 'empty']]);
    $record = applyFor($this->carol, $this->job);
    ($this->move)($record, 'shortlist');
    expect(AppNotification::query()->pluck('text')->all())->toBe(['on the list']);
    ($this->move)($record, 'reject');
    expect(AppNotification::query()->orderBy('id')->pluck('text')->all())->toBe(['on the list', 'moved on']);
});

test('an automation changes and adds records, and says so in their history', function () {
    $tasks = app(Collections::class)->create($this->admin, [
        'name' => 'Tasks', 'singular' => 'Task', 'key' => 'tasks', 'kind' => 'record',
        'fields' => [
            ['key' => 'what', 'label' => 'What', 'type' => 'text', 'required' => true], ['key' => 'application', 'label' => 'Application', 'type' => 'relationship', 'target' => 'applications'],
            ['key' => 'day', 'label' => 'Day', 'type' => 'date'],
        ],
        'app' => ['access' => ['view' => ['owner']]],
    ]);
    ($this->make)($this->applications, ['type' => 'created'], [
        ['type' => 'set_field', 'field' => 'office_note', 'value' => 'New'],
        ($this->status)('shortlisted'),
        ['type' => 'create', 'collection' => 'tasks', 'owner' => 'same', 'values' => [
            ['field' => 'what', 'source' => 'name'], ['field' => 'application', 'source' => '@item'], ['field' => 'day', 'value' => 'now'],
        ]],
    ]);
    $record = applyFor($this->carol, $this->job, ['name' => 'Carol'])->fresh();
    $task = $tasks->records()->sole();

    expect($record->status)->toBe('shortlisted')->and($record->values['office_note'])->toBe('New')
        ->and($task->user_id)->toBe($this->carol->getKey())->and($task->values)->toMatchArray(['what' => 'Carol', 'application' => [$record->getKey()], 'day' => now()->format('Y-m-d')])
        ->and($record->events()->where('event', 'moved')->sole()->details['automation'])->toBe('Test');

    // Nobody is named, and the person who applied got no rights from it.
    expect($record->events()->where('event', 'moved')->sole()->user_id)->toBeNull()
        ->and(fn () => app(Records::class)->move($this->carol, $record, 'reject', $record->lock_version))->toThrow(AuthorizationException::class);
});

test('entries tell when they are sent in and when they go live', function () {
    ($this->make)($this->jobs, ['type' => 'created'], [($this->email)(["staff:{$this->admin->getKey()}"], '{{title}} in {{city}}')]);
    ($this->make)($this->jobs, ['type' => 'published'], [($this->notify)(['owner'], 'live')]);
    ($this->make)($this->jobs, ['type' => 'published', 'again' => true], [($this->notify)(['owner'], 'live again')]);
    $submit = fn (?Entry $entry, string $city) => app(MemberEntries::class)->submit($this->alice, $this->jobs, $entry, ['title' => 'Cook'], ['city' => $city], [], $entry->lock_version ?? 0);
    $entry = $submit(null, 'Kano');
    Notification::assertSentTo($this->admin, AutomationEmail::class, fn (AutomationEmail $mail) => $mail->message === 'Cook in Kano' && str_contains((string) $mail->url, "/{$entry->getKey()}/edit"));

    app(ContentPublisher::class)->publish(cmsUser('editor'), $entry->fresh());
    $submit($entry->fresh(), 'Lagos');
    app(ContentPublisher::class)->publish(cmsUser('editor'), $entry->fresh());
    Notification::assertCount(1);
    expect(AppNotification::query()->orderBy('id')->pluck('text')->countBy()->all())->toBe(['live' => 1, 'live again' => 2])
        ->and(AppNotification::query()->first()->url)->toBe('/jobs/cook');
});

test('automations that set each other off stop at the limit and say why', function () {
    // Back and forth for ever.
    ($this->make)($this->applications, ($this->changed)('shortlisted'), [($this->status)('received')]);
    ($this->make)($this->applications, ($this->changed)('received'), [($this->status)('shortlisted')]);
    $record = applyFor($this->carol, $this->job);
    ($this->move)($record, 'shortlist');

    $stopped = AutomationRun::query()->where('status', AutomationRun::STOPPED)->sole();
    expect($stopped->error)->toContain('set each other off')->and(AutomationRun::query()->count())->toBe(Runner::MAX_DEPTH + 2)
        ->and(AppEvent::query()->max('depth'))->toBe(Runner::MAX_DEPTH + 1)->and(app(Automations::class)->retry($this->admin, $stopped))->toBeFalse();

    expect(fn () => ($this->make)($this->applications, ['type' => 'created'], [['type' => 'create', 'collection' => 'applications', 'owner' => 'same', 'values' => []]]))
        ->toThrow(ValidationException::class, 'again and again');
});

test('a change that is not saved sets nothing off, and a lost job is picked up by the scheduler', function () {
    Queue::fake();
    ($this->make)($this->applications, ['type' => 'created'], [($this->email)(['owner'])]);

    try {
        DB::transaction(function (): void {
            applyFor($this->carol, $this->job);
            throw new RuntimeException('stop');
        });
    } catch (RuntimeException) {
    }
    expect(AppEvent::query()->count())->toBe(0);
    Queue::assertNothingPushed();

    applyFor($this->carol, $this->job);
    Queue::assertPushed(ProcessAppEvent::class, 1);
    $this->artisan('app:automations')->assertSuccessful();
    expect(AutomationRun::query()->count())->toBe(0);

    $this->travel(3)->minutes();
    $this->artisan('app:automations')->assertSuccessful();
    Queue::assertPushed(RunAutomation::class, 1);
    $this->travel(3)->minutes();
    $this->artisan('app:automations')->assertSuccessful();
    Notification::assertSentToTimes($this->carol, AutomationEmail::class, 1);

    // The worker comes back and finds its old jobs.
    $event = AppEvent::query()->sole()->getKey();
    app(Runner::class)->process($event);
    app(Runner::class)->run(AutomationRun::query()->sole()->getKey());
    Notification::assertSentToTimes($this->carol, AutomationEmail::class, 1);
});

test('a worker that stops halfway never sends an email twice, and staff hear of one that may be lost', function () {
    Queue::fake();
    ($this->make)($this->applications, ['type' => 'created'], [($this->email)(['owner', 'linked:job']), ($this->notify)(['owner'])]);
    applyFor($this->carol, $this->job);
    app(Runner::class)->process(AppEvent::query()->sole()->getKey());
    $run = AutomationRun::query()->sole();

    // Killed while sending the second of two: one arrived, one is anybody's guess.
    $run->forceFill(['status' => AutomationRun::RUNNING, 'locked_by' => 'gone', 'locked_until' => now()->addMinutes(5), 'attempts' => 1])->save();
    $run->steps()->create(['position' => 0, 'user_id' => $this->carol->getKey(), 'action' => 'email', 'status' => AutomationStep::DONE]);
    $run->steps()->create(['position' => 0, 'user_id' => $this->alice->getKey(), 'action' => 'email', 'status' => AutomationStep::SENDING]);
    app(Runner::class)->run($run->getKey());
    expect($run->fresh()->status)->toBe(AutomationRun::RUNNING);

    $this->travel(6)->minutes();
    $this->artisan('app:automations');
    Notification::assertNothingSent();
    expect($run->fresh())->status->toBe(AutomationRun::FAILED)->error->toContain('may not have arrived')->and(AppNotification::query()->count())->toBe(1);

    expect(app(Automations::class)->retry($this->admin, $run->fresh()))->toBeTrue();
    app(Runner::class)->run($run->getKey());
    Notification::assertSentToTimes($this->alice, AutomationEmail::class, 1);
    Notification::assertNotSentTo($this->carol, AutomationEmail::class);
    expect($run->fresh()->status)->toBe(AutomationRun::DONE)->and(AppNotification::query()->count())->toBe(1);
});

test('an email that cannot be sent is tried a few times, only for who did not get it', function () {
    Queue::fake();
    ($this->make)($this->applications, ['type' => 'created'], [($this->email)(['owner', 'linked:job'])]);
    applyFor($this->carol, $this->job);
    $sent = collect();
    $this->broken = true;
    $real = Mockery::mock(Dispatcher::class);
    $real->shouldReceive('sendNow')->andReturnUsing(function (User $user) use ($sent): void {
        if ($this->broken && $user->is($this->alice)) {
            throw new RuntimeException('SMTP refused secret@example.com');
        }
        $sent->push($user->getKey());
    });
    $this->app->instance(Dispatcher::class, $real);
    app(Runner::class)->process(AppEvent::query()->sole()->getKey());
    $run = AutomationRun::query()->sole();
    app(Runner::class)->run($run->getKey());

    expect($run->fresh())->status->toBe(AutomationRun::WAITING)->attempts->toBe(1)->error->toContain('could not be sent')
        ->and(json_encode($run->steps()->get()).$run->fresh()->error)->not->toContain('secret@example.com');

    foreach ([1, 5, 30] as $minutes) {
        $this->artisan('app:automations');
        $this->travel($minutes + 1)->minutes();
    }
    $this->artisan('app:automations');
    expect($run->fresh())->status->toBe(AutomationRun::FAILED)->attempts->toBe(4)->and($sent->all())->toBe([$this->carol->getKey()]);

    $this->broken = false;
    app(Automations::class)->retry($this->admin, $run->fresh());
    app(Runner::class)->run($run->getKey());
    expect($run->fresh()->status)->toBe(AutomationRun::DONE)->and($sent->all())->toBe([$this->carol->getKey(), $this->alice->getKey()]);
});

test('switching off holds what is waiting, and what happens meanwhile is left alone', function () {
    Queue::fake();
    $automations = app(Automations::class);
    $automation = ($this->make)($this->applications, ['type' => 'created'], [($this->notify)(['owner'])]);
    $go = function (): void {
        AppEvent::query()->whereNull('processed_at')->pluck('id')->each(fn (int $id) => app(Runner::class)->process($id));
        AutomationRun::query()->pluck('id')->each(fn (int $id) => app(Runner::class)->run($id));
    };
    applyFor($this->carol, $this->job);
    app(Runner::class)->process(AppEvent::query()->sole()->getKey());
    $automations->switchOff($this->admin, $automation);
    applyFor($this->carol, $this->job);
    $go();
    expect(AppNotification::query()->count())->toBe(0)->and($automations->waiting($automation))->toBe(1)->and(AppEvent::query()->count())->toBe(1);

    $automations->switchOn($this->admin, $automation->fresh());
    $go();
    expect(AppNotification::query()->count())->toBe(1);

    // With apps off nothing is done, not even what had started.
    applyFor($this->carol, $this->job);
    app(Runner::class)->process(AppEvent::query()->whereNull('processed_at')->sole()->getKey());
    setSetting(Features::APPS, 'false');
    $go();
    expect(AppNotification::query()->count())->toBe(1)->and(AutomationRun::query()->latest('id')->first()->error)->toContain('switched off');
});

test('a run keeps the version it started with', function () {
    Queue::fake();
    $automation = ($this->make)($this->applications, ['type' => 'created'], [($this->notify)(['owner'], 'old words')]);
    applyFor($this->carol, $this->job);
    app(Runner::class)->process(AppEvent::query()->sole()->getKey());
    app(Automations::class)->update($this->admin, $automation->fresh(), 'Test', ['trigger' => ['type' => 'created'], 'actions' => [($this->notify)(['owner'], 'new words')]]);
    app(Runner::class)->run(AutomationRun::query()->sole()->getKey());
    expect(AppNotification::query()->sole()->text)->toBe('old words');
});

test('reminders go out once before a date, again when the date moves, and never late', function () {
    setSetting('site.timezone', 'Africa/Lagos');
    $this->travelTo('2026-03-10 08:00:00');
    $visits = app(Collections::class)->create($this->admin, [
        'name' => 'Visits', 'singular' => 'Visit', 'key' => 'visits', 'kind' => 'record',
        'fields' => [['key' => 'at', 'label' => 'At', 'type' => 'datetime', 'public' => false], ['key' => 'day', 'label' => 'Day', 'type' => 'date']],
        'app' => ['access' => ['view' => ['owner'], 'create' => ['members']]],
    ]);
    $date = fn (string $field, int $amount, string $unit, string $when, ?string $at = null) => ['type' => 'date', 'field' => $field, 'amount' => $amount, 'unit' => $unit, 'when' => $when, 'at' => $at];
    ($this->make)($visits, $date('at', 1, 'days', 'before'), [($this->notify)(['owner'], 'tomorrow')]);
    ($this->make)($visits, $date('day', 1, 'days', 'after', '09:30'), [($this->notify)(['owner'], 'day after')]);
    ($this->make)($visits, $date('created_at', 2, 'hours', 'after'), [($this->notify)(['owner'], 'two hours on')]);
    $this->travel(1)->minutes();
    $visit = app(Records::class)->create($this->admin, $visits, ['at' => '2026-03-12T10:00:00Z', 'day' => '2026-03-11'], panel: true, owner: $this->carol);
    // Made too late for a reminder.
    app(Records::class)->create($this->admin, $visits, ['at' => '2026-03-11T07:00:00Z'], panel: true);
    $texts = fn () => AppNotification::query()->orderBy('id')->pluck('text')->all();
    $at = function (string $time): void {
        $this->travelTo($time);
        $this->artisan('app:automations')->assertSuccessful();
    };

    $at('2026-03-10 10:00:30');
    expect($texts())->toBe([]);
    $at('2026-03-10 10:02:00');
    $at('2026-03-10 10:03:00');
    expect($texts())->toBe(['two hours on']);
    $at('2026-03-11 09:59:00');
    expect($texts())->toHaveCount(1);
    $at('2026-03-11 10:01:00');
    $at('2026-03-11 10:02:00');
    expect($texts())->toBe(['two hours on', 'tomorrow']);
    // Half past nine in Lagos is half past eight in UTC.
    $at('2026-03-12 08:29:00');
    expect($texts())->toHaveCount(2);
    $at('2026-03-12 08:30:00');
    expect($texts())->toHaveCount(3)->and($texts()[2])->toBe('day after');

    app(Records::class)->update($this->admin, $visit->fresh(), ['at' => '2026-03-20T10:00:00Z'], [], $visit->fresh()->lock_version, panel: true);
    $at('2026-03-19 09:00:00');
    $at('2026-03-19 10:00:00');
    expect($texts())->toHaveCount(4)->and(AppEvent::query()->whereNotNull('once')->count())->toBe(5);

    // Down for days: what is long past is left out.
    app(Records::class)->update($this->admin, $visit->fresh(), ['at' => '2026-03-25T10:00:00Z'], [], $visit->fresh()->lock_version, panel: true);
    $at('2026-03-28 10:00:00');
    expect($texts())->toHaveCount(4);
});

test('what cannot work or is not allowed is refused', function (array $change, string $message) {
    $definition = array_replace(['trigger' => ['type' => 'created'], 'conditions' => [], 'actions' => [($this->email)(['owner'])]], $change);
    expect(fn () => app(Automations::class)->create($this->admin, 'Test', $this->applications, $definition))->toThrow(ValidationException::class, $message);
})->with([
    'unknown trigger' => [['trigger' => ['type' => 'cron']], 'no longer here'],
    'unknown trigger key' => [['trigger' => ['type' => 'created', 'sql' => 'x']], 'trigger'],
    'nothing to do' => [['actions' => []], 'at least one'],
    'unknown action' => [['actions' => [['type' => 'webhook', 'url' => 'https://x']]], 'no longer here'],
    'typed address' => [['actions' => [['type' => 'email', 'to' => ['x@example.com'], 'subject' => 'a', 'message' => 'b']]], 'no longer here'],
    'member as staff' => [['actions' => [['type' => 'email', 'to' => ['staff:999999'], 'subject' => 'a', 'message' => 'b']]], 'can no longer see'],
    'unknown action key' => [['actions' => [['type' => 'status', 'status' => 'received', 'code' => 'x']]], 'Unknown setting'],
    'unknown status' => [['actions' => [['type' => 'status', 'status' => 'hired']]], 'no longer here'],
    'unknown word' => [['actions' => [['type' => 'email', 'to' => ['owner'], 'subject' => 'a', 'message' => '{{nothing}}']]], '{{nothing}}'],
    'private field' => [['actions' => [['type' => 'email', 'to' => ['owner'], 'subject' => 'a', 'message' => '{{office_note}}']]], 'is private'],
    'wrong comparison' => [['conditions' => [['field' => 'name', 'op' => 'more', 'value' => 1]]], 'how to compare'],
    'missing fields' => [['actions' => [['type' => 'create', 'collection' => 'jobs', 'owner' => 'same', 'values' => []]]], 'no longer here'],
    'too far off' => [['trigger' => ['type' => 'date', 'field' => 'created_at', 'amount' => 5000, 'unit' => 'days', 'when' => 'after']], 'a year'],
]);

test('only staff with the permission make automations, and none does more than they may', function () {
    $definition = fn (array $action) => ['trigger' => ['type' => 'created'], 'actions' => [$action]];
    expect(fn () => app(Automations::class)->create(cmsUser('editor'), 'Test', $this->applications, $definition(($this->email)(['owner']))))->toThrow(AuthorizationException::class);

    $editor = cmsUser('editor');
    $editor->givePermissionTo('manage_automations');
    $editor = $editor->fresh();
    app(Automations::class)->create($editor, 'Test', $this->applications, $definition(($this->email)(['owner'])));
    expect(fn () => app(Automations::class)->create($editor, 'Test', $this->applications, $definition(($this->status)('rejected'))))->toThrow(ValidationException::class, 'permission');
});

test('a field that goes is announced first, and the automation says what is wrong', function () {
    $automation = ($this->make)($this->applications, ['type' => 'created'], [['type' => 'set_field', 'field' => 'office_note', 'value' => 'x']]);
    $fields = array_values(array_filter($this->applications->fields(), fn (array $field) => $field['key'] !== 'office_note'));
    expect(implode(' ', app(Collections::class)->impact($this->applications, $fields)))->toContain('These automations use what you remove')->toContain('Test');
    app(Collections::class)->update($this->admin, $this->applications, ['name' => 'Applications', 'singular' => 'Application', 'fields' => $fields, 'app' => $this->applications->app()]);

    applyFor($this->carol, $this->job);
    expect(app(Automations::class)->problems($automation->fresh()))->not->toBe([])
        ->and(AutomationRun::query()->sole())->status->toBe(AutomationRun::FAILED)->error->toContain('is gone')->attempts->toBe(1);
});

test('changes made quietly, like an import, set nothing off', function () {
    ($this->make)($this->applications, ['type' => 'created'], [($this->notify)(['owner'])]);
    app(Outbox::class)->quietly(fn () => applyFor($this->carol, $this->job));
    expect(AppEvent::query()->count())->toBe(0);
    applyFor($this->carol, $this->job);
    expect(AppNotification::query()->count())->toBe(1);

    $this->travel(Automations::KEEP_DAYS + 1)->days();
    app(Automations::class)->prune();
    expect(AutomationRun::query()->count())->toBe(0)->and(AppEvent::query()->count())->toBe(0);
});

test('members find their messages in their account, and only their own', function () {
    $page = publishContent(Page::class, pageInput(['title' => 'Mine', 'slug' => 'mine', 'visibility' => ContentVisibility::SignedIn->value]));
    ($this->make)($this->applications, ['type' => 'created'], [['page_id' => $page->getKey()] + ($this->notify)(['owner', 'linked:job'], 'For {{recipient_name}}')]);
    $record = applyFor($this->carol, $this->job);
    $mine = AppNotification::query()->where('user_id', $this->carol->getKey())->sole();
    $other = AppNotification::query()->where('user_id', $this->alice->getKey())->sole();

    $props = $this->actingAs($this->carol)->get('/account')->assertOk()->inertiaProps();
    expect($props['messages'])->toHaveCount(1)->and($props['messages'][0])->toMatchArray(['text' => "For {$this->carol->name}", 'unread' => true, 'has_link' => true])
        ->and($props['unreadMessages'])->toBe(1);

    $this->post("/account/messages/{$other->getKey()}")->assertNotFound();
    $this->post("/account/messages/{$mine->getKey()}")->assertRedirect("/mine?applications={$record->getKey()}");
    $this->post('/account/messages/read')->assertRedirect();
    expect(AppNotification::unread($this->carol))->toBe(0)->and($other->fresh()->read_at)->toBeNull()
        ->and(app(MemberData::class)->export($this->carol)['messages'])->toHaveCount(1);

    $this->carol->delete();
    expect(AppNotification::query()->count())->toBe(0);
});
