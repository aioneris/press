<?php

use App\Filament\Pages\SetUp;
use App\Filament\Resources\AutomationResource;
use App\Filament\Resources\AutomationResource\Pages\AutomationHistory;
use App\Filament\Resources\AutomationResource\Pages\CreateAutomation;
use App\Filament\Resources\AutomationResource\Pages\EditAutomation;
use App\Filament\Resources\AutomationResource\Pages\ListAutomations;
use App\Models\Automation;
use App\Models\AutomationRun;
use App\Services\Apps\Records;
use App\Services\Automations\Automations;
use App\Services\Collections\Collections;
use App\Services\Operations\HealthChecks;
use App\Support\Features;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Notification;
use Livewire\Livewire;

beforeEach(function () {
    Notification::fake();
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    setSetting(SetUp::SETTING, 'true');
    ['jobs' => $this->jobs, 'applications' => $this->applications] = jobBoard();
    $this->alice = appMember('employer');
    $this->carol = appMember('candidate');
    $this->job = publishJob($this->alice);
    $this->admin = cmsUser('administrator');
});

test('staff make an automation with every kind of action, and it comes back as it was', function () {
    app(Collections::class)->create($this->admin, ['name' => 'Tasks', 'singular' => 'Task', 'key' => 'tasks', 'kind' => 'record', 'fields' => [
        ['key' => 'what', 'label' => 'What', 'type' => 'text', 'required' => true], ['key' => 'fee', 'label' => 'Fee', 'type' => 'money', 'currency' => 'USD'],
    ]]);
    $this->actingAs($this->admin);
    $form = [
        'name' => 'Welcome', 'collection_id' => $this->applications->getKey(),
        'trigger' => ['type' => 'status_changed', 'to' => ['shortlisted']],
        'conditions' => [['field' => 'score', 'op' => 'empty'], ['field' => '@status', 'op' => 'is', 'value' => 'shortlisted'], ['field' => 'name', 'op' => 'is_not', 'value' => 'Nobody']],
        'actions' => [
            ['type' => 'email', 'data' => ['to' => ['owner', "staff:{$this->admin->getKey()}"], 'subject' => 'News', 'message' => 'Hello {{name}}']],
            ['type' => 'notify', 'data' => ['to' => ['owner'], 'message' => 'Hello']],
            ['type' => 'set_field', 'data' => ['field' => 'score', 'value' => '4.5']],
            ['type' => 'create', 'data' => ['collection' => 'tasks', 'owner' => 'same', 'values' => [['field' => 'what', 'source' => 'name'], ['field' => 'fee', 'value' => '12.50']]]],
        ],
    ];
    Livewire::test(CreateAutomation::class)->set('data.collection_id', $this->applications->getKey())->fillForm($form)->call('create')->assertHasNoFormErrors();
    $automation = Automation::query()->sole();
    $definition = $automation->version->definition;

    expect($automation->isEnabled())->toBeFalse()->and($definition['conditions'][1])->toBe(['field' => '@status', 'op' => 'is', 'value' => 'shortlisted'])
        ->and($definition['actions'][2]['value'])->toBe(4.5)->and($definition['actions'][3]['values'][1]['value'])->toBe(1250);

    // Saving it unchanged makes no new version; switching it on makes it work.
    $edit = Livewire::test(EditAutomation::class, ['record' => $automation->getKey()])->assertSee('It is off.')
        ->call('save')->assertHasNoFormErrors();
    expect($automation->fresh()->active_version_id)->toBe($automation->active_version_id);
    $edit->callAction('switch');
    $record = applyFor($this->carol, $this->job);
    app(Records::class)->move($this->alice, $record, 'shortlist', $record->lock_version);
    expect(AutomationRun::query()->sole()->status)->toBe(AutomationRun::DONE)->and($record->fresh()->values['score'])->toBe(4.5);

    $this->get(AutomationResource::getUrl())->assertOk()->assertSee('It becomes Shortlisted');
    Livewire::test(AutomationHistory::class, ['record' => $automation->getKey()])->assertSee('Done')->mountTableAction('details', AutomationRun::query()->sole())->assertMountedActionModalSee($this->carol->email);
    $this->get(AutomationResource::getUrl('runs', ['record' => $automation]))->assertOk();
});

test('mistakes are shown where they are', function () {
    $this->actingAs($this->admin);
    Livewire::test(CreateAutomation::class)->set('data.collection_id', $this->applications->getKey())->fillForm([
        'name' => 'x', 'collection_id' => $this->applications->getKey(), 'trigger' => ['type' => 'created'],
        'actions' => ['one' => ['type' => 'email', 'data' => ['to' => ['owner'], 'subject' => 'Hi', 'message' => '{{office_note}}']]],
    ])->call('create')->assertHasErrors('data.actions.one.data.message');
    expect(Automation::query()->count())->toBe(0);
});

test('a failed run is tried again from its history, and a waiting one is stopped', function () {
    $this->actingAs($this->admin);
    $automation = app(Automations::class)->create($this->admin, 'Test', $this->applications, ['trigger' => ['type' => 'created'], 'actions' => [['type' => 'notify', 'to' => ['owner'], 'message' => 'Hi']]]);
    app(Automations::class)->switchOn($this->admin, $automation);
    applyFor($this->carol, $this->job);
    $run = AutomationRun::query()->sole();
    $history = fn () => Livewire::test(AutomationHistory::class, ['record' => $automation->getKey()]);
    $history()->assertTableActionHidden('retry', $run)->assertTableActionHidden('stop', $run);

    $run->forceFill(['status' => AutomationRun::FAILED])->save();
    expect(AutomationResource::getNavigationBadge())->toBe('1');
    $history()->callTableAction('retry', $run);
    expect($run->fresh()->status)->toBe(AutomationRun::DONE);

    $run->forceFill(['status' => AutomationRun::WAITING, 'next_at' => now()->addHour()])->save();
    $history()->callTableAction('stop', $run);
    expect($run->fresh()->status)->toBe(AutomationRun::STOPPED);
});

test('only staff with the permission see automations, and they are warned when nothing runs them', function () {
    $this->actingAs(cmsUser('editor'))->get(AutomationResource::getUrl())->assertForbidden();
    $this->flushSession();
    $this->actingAs($this->admin);
    Livewire::test(ListAutomations::class)->assertSee('held up')->assertSee('schedule:run');
    HealthChecks::recordSchedulerHeartbeat();
    Livewire::test(ListAutomations::class)->assertDontSee('held up');
    setSetting(Features::APPS, 'false');
    $this->get(AutomationResource::getUrl())->assertForbidden();
});
