<?php

use App\Filament\Resources\ContentCollectionResource\Pages\EditCollection;
use App\Models\AppRecord;
use App\Models\ContentCollection;
use App\Services\Apps\Records;
use App\Services\Collections\Collections;
use App\Services\Content\ReusableSections;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/*
| A link can be "one for each person": Carol applies once for each job.
*/

beforeEach(function () {
    ['applications' => $this->applications] = jobBoard();
    $this->admin = cmsUser('administrator');
    $this->alice = appMember('employer');
    $this->carol = appMember('candidate');
    $this->baker = publishJob($this->alice);
    $this->driver = publishJob($this->alice, 'Driver');
    $this->once = function (bool $on = true): void {
        $fields = array_map(fn (array $field) => $field['key'] === 'job' ? ['once' => $on] + $field : $field, $this->applications->fields());
        $this->applications = app(Collections::class)->update($this->admin, $this->applications->fresh(), ['name' => 'Applications', 'singular' => 'Application', 'fields' => $fields]);
    };
});

test('without the setting, people can apply as often as they like', function () {
    applyFor($this->carol, $this->baker);
    applyFor($this->carol, $this->baker);
    expect(AppRecord::query()->count())->toBe(2);
});

test('each person applies once for a job', function () {
    ($this->once)();
    $first = applyFor($this->carol, $this->baker);

    expect(fn () => applyFor($this->carol, $this->baker))->toThrow(ValidationException::class, 'You have already sent one for this.');
    // Another job, and another person, are fine.
    $second = applyFor($this->carol, $this->driver);
    applyFor(appMember('candidate'), $this->baker);

    // Nor by changing one that is there.
    $records = app(Records::class);
    expect(fn () => $records->update($this->carol, $second, ['job' => [$this->baker->getKey()]], [], $second->lock_version))->toThrow(ValidationException::class);
    $records->update($this->carol, $first, ['name' => 'Carol C.'], [], $first->lock_version);
    expect(AppRecord::query()->count())->toBe(3);

    // Staff cannot add a second for somebody either. Without a person there is nobody to count for.
    $staff = fn ($owner) => $records->create($this->admin, $this->applications, ['job' => [$this->baker->getKey()], 'name' => 'x'], panel: true, owner: $owner);
    expect(fn () => $staff($this->carol))->toThrow(ValidationException::class, 'This person already has one');
    $staff(null);
    $staff(null);

    // A deleted one makes room.
    $records->delete($this->carol, $first->fresh());
    applyFor($this->carol, $this->baker);
});

test('those that were there before the rule stay, and can be changed', function () {
    applyFor($this->carol, $this->baker);
    $second = applyFor($this->carol, $this->baker);
    ($this->once)();

    $second = $second->fresh();
    app(Records::class)->update($this->carol, $second, ['name' => 'Still mine'], [], $second->lock_version);
    expect($second->fresh()->values['name'])->toBe('Still mine')
        ->and(fn () => applyFor($this->carol, $this->baker))->toThrow(ValidationException::class);
});

test('the page of a job says so in place of the form', function () {
    ($this->once)();
    $sections = app(ReusableSections::class);
    $layout = $sections->create($this->admin, 'Job page', [['type' => 'record_form', 'data' => ['collection' => 'applications']]]);
    $layout = $sections->publish($this->admin, $layout, $layout->fresh()->lock_version);
    ContentCollection::query()->where('key', 'jobs')->sole()->forceFill(['layout_section_id' => $layout->getKey()])->save();

    $form = fn () => shownBlock($this->get('/jobs/baker')->assertOk(), 'record_form');
    $this->actingAs($this->carol);
    expect($form()['form'])->not->toBeNull();
    applyFor($this->carol, $this->baker);
    expect($form()['form'])->toBeNull()->and($form()['notice']['text'])->toBe('You have already sent one for this.');

    $this->actingAs(appMember('candidate'));
    expect($form()['form'])->not->toBeNull();
});

test('it is switched on in the collection, and only there', function () {
    $this->actingAs($this->admin);
    $page = Livewire::test(EditCollection::class, ['record' => $this->applications->getKey()]);
    $row = collect($page->get('data.fields'))->search(fn (array $field) => $field['key'] === 'job');
    $page->set("data.fields.{$row}.once", true)->call('save')->assertHasNoErrors();
    expect(array_column($this->applications->fresh()->fields(), 'once', 'key'))->toMatchArray(['job' => true, 'name' => false]);

    // Means nothing for other kinds of fields.
    $fields = array_map(fn (array $field) => ['once' => true] + $field, $this->applications->fresh()->fields());
    $saved = app(Collections::class)->update($this->admin, $this->applications->fresh(), ['name' => 'Applications', 'singular' => 'Application', 'fields' => $fields]);
    expect(array_filter(array_column($saved->fields(), 'once', 'key')))->toBe(['job' => true]);
});
