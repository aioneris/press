<?php

use App\Filament\Pages\SetUp;
use App\Filament\Resources\ContentCollectionResource;
use App\Filament\Resources\ContentCollectionResource\Pages\CreateCollection;
use App\Filament\Resources\ContentCollectionResource\Pages\EditCollection;
use App\Filament\Resources\EntryResource\Pages\CreateEntry;
use App\Filament\Resources\EntryResource\Pages\EditEntry;
use App\Filament\Resources\EntryResource\Pages\ListEntries;
use App\Filament\Resources\PageResource\Pages\CreatePage;
use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\Page;
use App\Models\ReusableSection;
use App\Services\Content\ContentDraftService;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    setSetting(SetUp::SETTING, 'true');
    $this->homes = propertyCollection();
    $this->editor = cmsUser('editor');
    $this->admin = cmsUser('administrator');
});

test('an administrator defines a collection and its fields', function () {
    $this->actingAs($this->admin);

    Livewire::test(CreateCollection::class)
        ->fillForm(['name' => 'Courses', 'singular' => 'Course', 'path' => '/courses/', 'fields' => [
            (string) Str::uuid() => ['label' => 'Fee', 'type' => 'money', 'currency' => 'ngn', 'default' => '1500.50', 'public' => true, 'filterable' => true],
            (string) Str::uuid() => ['label' => 'Level', 'type' => 'choice', 'public' => true, 'options' => [(string) Str::uuid() => ['label' => 'Beginner']]],
        ]])
        ->call('create')
        ->assertHasNoFormErrors();

    $courses = ContentCollection::query()->with('schema')->where('key', 'courses')->sole();
    [$fee, $level] = $courses->fields();
    expect($courses->path)->toBe('courses')
        ->and($fee)->key->toBe('fee')->currency->toBe('NGN')->default->toBe(150050)->filterable->toBeTrue()
        ->and($level['options'])->toBe([['value' => 'beginner', 'label' => 'Beginner']]);

    // Opening and saving it again changes nothing.
    Livewire::test(EditCollection::class, ['record' => $courses->id])->call('save')->assertHasNoFormErrors();
    expect($courses->fresh()->fields())->toBe($courses->fields())
        ->and($courses->fresh()->active_schema_id)->toBe($courses->active_schema_id);
});

test('mistakes in a field show next to it', function () {
    $this->actingAs($this->admin);
    $item = (string) Str::uuid();

    Livewire::test(CreateCollection::class)
        ->fillForm(['name' => 'Courses', 'singular' => 'Course', 'path' => 'admin', 'fields' => []])
        ->call('create')
        ->assertHasErrors(['data.path']);
    Livewire::test(CreateCollection::class)
        ->fillForm(['name' => 'Courses', 'singular' => 'Course', 'fields' => [$item => ['label' => 'Fee', 'type' => 'money', 'currency' => 'XQZ', 'public' => true]]])
        ->call('create')
        ->assertHasErrors(["data.fields.{$item}.currency"]);

    expect(ContentCollection::query()->count())->toBe(1);
});

test('saving changed fields asks first when live entries are affected', function () {
    $villa = publishContent(Entry::class, entryInput($this->homes, 'Villa', ['price' => 100]));
    $this->actingAs($this->admin);

    $page = Livewire::test(EditCollection::class, ['record' => $this->homes->id]);
    $fields = collect($page->get('data.fields'))->reject(fn (array $field) => $field['key'] === 'price')->all();
    $page->set('data.fields', $fields)
        ->mountAction(TestAction::make('save')->schemaComponent('form-actions', schema: 'content'))
        ->assertMountedActionModalSee('is removed from 1 live entry')
        ->callMountedAction()
        ->assertHasNoErrors();

    expect(array_column($this->homes->fresh()->fields(), 'key'))->not->toContain('price')
        ->and($villa->fresh()->publishedVersion->get('values')['price'])->toBe(100);

    // Nothing to warn about: one click saves.
    Livewire::test(EditCollection::class, ['record' => $this->homes->id])
        ->fillForm(['name' => 'Our homes'])
        ->callAction(TestAction::make('save')->schemaComponent('form-actions', schema: 'content'))
        ->assertHasNoErrors();
    expect($this->homes->fresh()->name)->toBe('Our homes');
});

test('an editor writes, changes and publishes an entry', function () {
    $this->actingAs($this->editor);

    Livewire::withQueryParams(['collection' => 'properties'])->test(CreateEntry::class)
        ->assertSee('New property')
        ->fillForm([
            'title' => 'Sea View', 'slug' => 'sea-view', 'visibility' => 'public',
            'values' => ['price' => '250000.50', 'bedrooms' => '4', 'city' => 'lagos', 'details' => richText('Quiet.'), 'owner_phone' => '0800'],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $entry = Entry::query()->sole();
    expect($entry->draftVersion->get('values'))->toMatchArray(['price' => 25000050, 'bedrooms' => 4, 'city' => 'lagos', 'owner_phone' => '0800'])
        ->and($entry->collection_id)->toBe($this->homes->id);

    Livewire::test(EditEntry::class, ['record' => $entry->id])
        ->assertSchemaStateSet(['values.price' => '250000.50', 'title' => 'Sea View'])
        ->fillForm(['values.bedrooms' => 5])
        ->call('save')
        ->assertHasNoFormErrors()
        ->callAction('publish');

    expect($entry->fresh()->isLive())->toBeTrue()
        ->and($entry->fresh()->publishedVersion->get('values'))->toMatchArray(['price' => 25000050, 'bedrooms' => 5]);
    $this->get('/directory/properties/sea-view')->assertOk();
});

test('a wrong value shows on its field', function () {
    $this->homes = propertyCollection(['name' => 'Rooms', 'path' => 'rooms', 'fields' => [['label' => 'Website', 'type' => 'url'], ['label' => 'Beds', 'type' => 'number', 'required' => true]]]);
    $this->actingAs($this->editor);

    Livewire::withQueryParams(['collection' => 'rooms'])->test(CreateEntry::class)
        ->fillForm(['title' => 'Room', 'slug' => 'room', 'visibility' => 'public', 'values' => ['website' => 'ftp://example.com', 'beds' => '1.1234567']])
        ->call('create')
        ->assertHasErrors(['data.values.website']);
    Livewire::withQueryParams(['collection' => 'rooms'])->test(CreateEntry::class)
        ->fillForm(['title' => 'Room', 'slug' => 'room', 'visibility' => 'public', 'values' => ['beds' => '1.1234567']])
        ->call('create')
        ->assertHasErrors(['data.values.beds']);
    expect(Entry::query()->count())->toBe(0);
});

test('each collection has its own menu item and list', function () {
    $jobs = propertyCollection(['name' => 'Jobs', 'singular' => 'Job', 'path' => 'jobs', 'fields' => []]);
    $home = app(ContentDraftService::class)->create($this->editor, Entry::class, entryInput($this->homes, 'A home'));
    $job = app(ContentDraftService::class)->create($this->editor, Entry::class, entryInput($jobs, 'A job'));
    $this->actingAs($this->editor);

    $this->get('/admin')->assertOk()->assertSee('collection=properties')->assertSee('collection=jobs')->assertDontSee('Manage collections');
    $this->get('/admin/entries?collection=jobs')->assertOk()->assertSee('A job')->assertDontSee('A home');
    $this->get('/admin/entries/'.$home->id.'/edit')->assertOk()->assertSee('Bedrooms');
    $this->get('/admin/entries/'.$home->id.'/history')->assertOk();
    Livewire::withQueryParams(['collection' => 'jobs'])->test(ListEntries::class)->assertCanSeeTableRecords([$job])->assertCanNotSeeTableRecords([$home]);
});

test('the open collection is marked in the menu', function () {
    propertyCollection(['name' => 'Jobs', 'singular' => 'Job', 'path' => 'jobs', 'fields' => []]);
    $html = $this->actingAs($this->editor)->get('/admin/entries?collection=jobs')->assertOk()->getContent();

    preg_match_all('/<li[^>]*fi-sidebar-item fi-active[^>]*>\s*<a[^>]*href="([^"]*)"/s', $html, $active);
    expect($active[1])->toBe([url('/admin/entries?collection=jobs')]);
});

test('editors cannot open the collection settings', function () {
    $this->actingAs($this->editor)->get('/admin/collections')->assertForbidden();
    $this->get('/admin/collections/'.$this->homes->id.'/edit')->assertForbidden();
    $this->actingAs($this->admin)->get('/admin/collections')->assertOk()->assertSee('Properties');
});

test('an administrator makes a layout and a list page from a collection', function () {
    $this->actingAs($this->admin);
    publishContent(Entry::class, entryInput($this->homes, 'Villa', ['price' => 100]));

    Livewire::test(EditCollection::class, ['record' => $this->homes->id])->callAction('layout')->assertHasNoErrors();
    expect(ReusableSection::query()->sole()->id)->toBe($this->homes->fresh()->layout_section_id);

    Livewire::test(EditCollection::class, ['record' => $this->homes->id])->callAction('listPage')->assertHasNoErrors();
    $page = Page::query()->sole();
    expect($page->draft_slug)->toBe('directory/properties')->and($page->isLive())->toBeFalse();

    // The block's settings open in the page editor and save as they were.
    $blocks = $page->draftVersion->get('blocks');
    Livewire::test(EditPage::class, ['record' => $page->id])->assertSee('Filters visitors can use')->call('save')->assertHasNoFormErrors();
    expect($page->fresh()->draftVersion->get('blocks')[0]['data'])->toEqual($blocks[0]['data']);
});

test('an editor adds a list to a page, and cannot name a field that does not exist', function () {
    $this->actingAs($this->editor);
    $block = fn (array $data) => [(string) Str::uuid() => ['type' => 'collection_list', 'data' => ['variant' => 'grid', 'collection' => 'properties', 'count' => 6, 'columns' => 3, 'sort' => 'price:asc', ...$data, 'settings' => []]]];
    $fill = fn (string $slug, array $data) => Livewire::test(CreatePage::class)
        ->fillForm(['title' => 'Homes', 'slug' => $slug, 'visibility' => 'public', 'template' => 'default', 'blocks' => $block($data)])
        ->call('create');

    $fill('homes', ['field_keys' => ['price'], 'filter_keys' => ['city']])->assertHasNoErrors();
    expect(Page::query()->sole()->draftVersion->get('blocks')[0]['data'])->toMatchArray(['field_keys' => ['price'], 'filter_keys' => ['city'], 'sort' => 'price:asc']);

    $fill('other', ['field_keys' => ['colour']])->assertHasErrors();
});

test('a collection is deleted from its settings', function () {
    $this->actingAs($this->admin);

    Livewire::test(EditCollection::class, ['record' => $this->homes->id])->callAction('delete')->assertRedirect(ContentCollectionResource::getUrl());
    expect(ContentCollection::query()->count())->toBe(0);
});
