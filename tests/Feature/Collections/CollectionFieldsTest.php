<?php

use App\Jobs\RebuildCollectionIndex;
use App\Models\ContentCollection;
use App\Models\ContentVersion;
use App\Models\Entry;
use App\Models\Page;
use App\Services\Collections\Collections;
use App\Services\Collections\EntryFields;
use App\Services\Collections\EntryIndex;
use App\Services\Content\ContentDraftService;
use App\Services\Content\ContentPublisher;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->admin = cmsUser('administrator');
    $this->collections = app(Collections::class);
    $this->homes = propertyCollection();
    $this->villa = publishContent(Entry::class, entryInput($this->homes, 'Villa', ['price' => 25000000, 'city' => 'lagos']));
});

/**
 * @param  array<string, array<string, mixed>|null>  $changes  By field key; null removes it.
 * @param  list<array<string, mixed>>  $new
 */
function changeFields(ContentCollection $collection, array $changes = [], array $new = [], array $attributes = []): ContentCollection
{
    $fields = collect($collection->fresh()->fields())
        ->reject(fn (array $field) => array_key_exists($field['key'], $changes) && $changes[$field['key']] === null)
        ->map(fn (array $field) => [...$field, ...$changes[$field['key']] ?? []])
        ->push(...$new)->values()->all();

    return app(Collections::class)->update(test()->admin, $collection->fresh(), [...$collection->only(['name', 'singular', 'path', 'description']), 'fields' => $fields, ...$attributes]);
}

test('field keys come from the names and never clash', function () {
    $collection = propertyCollection(['name' => 'Things', 'path' => null, 'fields' => [
        ['label' => 'Title', 'type' => 'text'],
        ['label' => 'Size (m²)', 'type' => 'number'],
        ['label' => 'Size m2', 'type' => 'number'],
        ['label' => '!!!', 'type' => 'text'],
    ]]);
    $keys = array_column($collection->fields(), 'key');

    expect($keys)->toHaveCount(4)->and(array_unique($keys))->toHaveCount(4)
        ->and($keys[0])->toBe('title_2')
        ->and($keys)->each->toMatch(EntryFields::KEY_PATTERN);
});

test('bad fields are refused', function (array $field, string $error) {
    try {
        propertyCollection(['name' => 'Bad', 'path' => 'bad', 'fields' => [$field]]);
        $this->fail('The collection was saved.');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toContain($error);
    }
})->with([
    'a choice without choices' => [['label' => 'Kind', 'type' => 'choice'], 'fields.0.options'],
    'an unknown currency' => [['label' => 'Price', 'type' => 'money', 'currency' => 'XQZ'], 'fields.0.currency'],
    'an unknown kind' => [['label' => 'Price', 'type' => 'password'], 'fields.0.type'],
    'a built-in key' => [['key' => 'slug', 'label' => 'Slug', 'type' => 'text'], 'fields.0.key'],
    'a starting value that does not fit' => [['label' => 'Rooms', 'type' => 'number', 'default' => 'many'], 'fields.0.default'],
]);

test('the kind of a field cannot change, not even by removing it first', function () {
    changeFields($this->homes, ['bedrooms' => null]);

    expect(fn () => changeFields($this->homes, new: [['key' => 'bedrooms', 'label' => 'Bedrooms', 'type' => 'text']]))->toThrow(ValidationException::class)
        ->and(fn () => changeFields($this->homes, ['price' => ['type' => 'text']]))->toThrow(ValidationException::class);

    // A new field with the old name gets a key of its own.
    $fields = changeFields($this->homes, new: [['label' => 'Bedrooms', 'type' => 'text']])->fields();
    expect(end($fields)['key'])->toBe('bedrooms_2');
});

test('a removed field keeps what was typed, also after saving the entry', function () {
    changeFields($this->homes, ['price' => null]);
    $this->assertDatabaseMissing('entry_values', ['field_key' => 'price']);
    expect($this->get('/directory/properties/villa')->getContent())->not->toContain('$250,000');

    $drafts = app(ContentDraftService::class);
    $entry = $this->villa->fresh();
    $input = $drafts->inputFromSnapshot($entry->draftVersion->content);
    $drafts->saveDraft($this->admin, $entry, ['title' => 'New name', 'values' => ['city' => 'lagos']] + $input, $entry->lock_version);
    app(ContentPublisher::class)->publish($this->admin, $entry->fresh());

    changeFields($this->homes, new: [['key' => 'price', 'label' => 'Price', 'type' => 'money', 'currency' => 'USD', 'filterable' => true]]);
    expect($this->get('/directory/properties/villa')->getContent())->toContain('$250,000')->toContain('New name');
    $this->assertDatabaseHas('entry_values', ['field_key' => 'price', 'number_value' => 25000000]);
});

test('a starting value shows on entries saved before the field was there', function () {
    changeFields($this->homes, new: [['label' => 'Status', 'type' => 'text', 'default' => 'For sale', 'required' => true, 'searchable' => true]]);

    expect($this->get('/directory/properties/villa')->getContent())->toContain('For sale')
        ->and(searchPaths('sale'))->toBe(['/directory/properties/villa']);
});

test('changing fields says what happens to live entries and lists first', function () {
    publishContent(Page::class, pageInput(['title' => 'Our homes', 'blocks' => [['type' => 'collection_list', 'data' => ['collection' => 'properties', 'field_keys' => ['price']]]]]));
    $fields = collect($this->homes->fields());
    $impact = fn (Closure $change) => implode("\n", $this->collections->impact($this->homes, $fields->map($change)->filter()->values()->all()));

    expect($impact(fn ($field) => $field))->toBe('')
        ->and($impact(fn ($field) => $field['key'] === 'price' ? null : $field))->toContain('“Price” is removed from 1 live entry')->toContain('Our homes')
        ->and($impact(fn ($field) => $field['key'] === 'bedrooms' ? ['required' => true] + $field : $field))->toContain('“Bedrooms” is now required and empty in 1 live entry')
        ->and($impact(fn ($field) => $field['key'] === 'owner_phone' ? ['public' => true] + $field : $field))->toContain('was private')
        ->and($impact(fn ($field) => $field['key'] === 'city' ? ['options' => [['label' => 'Abuja']]] + $field : $field))->toContain('loses a choice used by 1 live entry');
});

test('a new address keeps the old ones working', function () {
    changeFields($this->homes, attributes: ['path' => 'homes']);
    $this->get('/directory/properties/villa')->assertRedirect('/homes/villa')->assertStatus(301);
    $this->get('/homes/villa')->assertOk();
    expect(searchPaths('villa'))->toBe(['/homes/villa']);

    changeFields($this->homes, attributes: ['path' => 'directory/properties']);
    $this->get('/directory/properties/villa')->assertOk();
    $this->get('/homes/villa')->assertRedirect('/directory/properties/villa');
});

test('an address must be free and valid', function (string $path) {
    expect(fn () => propertyCollection(['name' => 'Other', 'path' => $path]))->toThrow(ValidationException::class);
})->with(['admin/things', 'directory/properties', 'Has Spaces', 'a/b/c/d/e/f']);

test('a collection without an address has lists but no pages', function () {
    $team = propertyCollection(['name' => 'Partners', 'path' => null, 'fields' => []]);
    publishContent(Entry::class, entryInput($team, 'Acme'));
    publishContent(Page::class, pageInput(['slug' => 'partners', 'blocks' => [['type' => 'collection_list', 'data' => ['collection' => 'partners']]]]));

    expect($this->get('/partners')->inertiaProps('page.blocks.0.data.entries.0'))->title->toBe('Acme')->url->toBeNull()
        ->and(searchPaths('acme'))->toBe([]);
    $this->get('/partners/acme')->assertNotFound();
});

test('large collections are refreshed in the background, continuing where they stopped', function () {
    $second = publishContent(Entry::class, entryInput($this->homes, 'Flat', ['bedrooms' => 2]));
    DB::table('entry_values')->delete();

    (new RebuildCollectionIndex($this->homes->id))->handle(app(EntryIndex::class));
    $this->assertDatabaseHas('entry_values', ['entry_id' => $this->villa->id, 'field_key' => 'price']);
    $this->assertDatabaseHas('entry_values', ['entry_id' => $second->id, 'field_key' => 'bedrooms']);
});

test('a collection is only deleted once nothing of it is live', function () {
    expect(fn () => $this->collections->delete($this->admin, $this->homes))->toThrow(ValidationException::class);

    app(ContentPublisher::class)->unpublish($this->admin, $this->villa->fresh());
    $this->collections->delete($this->admin, $this->homes);

    expect(ContentCollection::query()->count())->toBe(0)
        ->and(Entry::query()->withTrashed()->count())->toBe(0)
        ->and(ContentVersion::query()->where('versionable_type', 'entry')->count())->toBe(0);
});

test('editors write entries, administrators define the fields', function () {
    $editor = cmsUser('editor');

    expect(fn () => $this->collections->create($editor, ['name' => 'X', 'singular' => 'X']))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->collections->update($editor, $this->homes, ['name' => 'X', 'singular' => 'X']))->toThrow(AuthorizationException::class)
        ->and(fn () => app(ContentDraftService::class)->create(cmsUser('user'), Entry::class, entryInput($this->homes, 'No')))->toThrow(AuthorizationException::class)
        ->and(app(ContentDraftService::class)->create($editor, Entry::class, entryInput($this->homes, 'Yes')))->toBeInstanceOf(Entry::class);
});

test('money keeps the decimals of its currency', function () {
    expect(EntryFields::toMinorUnits('1,250.5', 'USD'))->toBe(125050)
        ->and(EntryFields::toMinorUnits('1250', 'JPY'))->toBe(1250)
        ->and(EntryFields::toMinorUnits('1.234', 'KWD'))->toBe(1234)
        ->and(EntryFields::toMinorUnits('x', 'USD'))->toBeNull()
        ->and(EntryFields::toMajorUnits(125050, 'USD'))->toBe('1250.50')
        ->and(EntryFields::toMajorUnits(1250, 'JPY'))->toBe('1250');
});
