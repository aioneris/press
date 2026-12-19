<?php

use App\Blocks\BlockRegistry;
use App\Filament\Pages\SetUp;
use App\Filament\Resources\AppRecordResource;
use App\Filament\Resources\AppRecordResource\Pages\CreateRecord;
use App\Filament\Resources\AppRecordResource\Pages\EditRecord;
use App\Filament\Resources\AppRecordResource\Pages\ListRecords;
use App\Filament\Resources\AppRoleResource;
use App\Filament\Resources\AppRoleResource\Pages\ManageAppRoles;
use App\Filament\Resources\ContentCollectionResource\Pages\CreateCollection;
use App\Filament\Resources\ContentCollectionResource\Pages\EditCollection;
use App\Filament\Resources\EntryResource;
use App\Filament\Resources\EntryResource\Pages\EditEntry;
use App\Filament\Resources\PageResource\Pages\CreatePage;
use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Filament\Resources\UserResource\Pages\EditUser;
use App\Models\AppRecord;
use App\Models\AppRole;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\Page;
use App\Services\Apps\RecordExport;
use App\Services\Apps\Records;
use App\Services\Collections\Collections;
use App\Support\Features;
use Filament\Facades\Filament;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    setSetting(SetUp::SETTING, 'true');
    Storage::fake(config('cms.media.private_disk'));
    ['jobs' => $this->jobs, 'applications' => $this->applications] = jobBoard();
    $this->alice = appMember('employer');
    $this->carol = appMember('candidate');
    $this->job = publishJob($this->alice);
    $this->record = applyFor($this->carol, $this->job);
    $this->admin = cmsUser('administrator');
});

test('records have their own place in the panel, for staff with the permission', function () {
    $this->actingAs($this->admin)->get(AppRecordResource::listUrl($this->applications))->assertOk()->assertSee('Applications')->assertSee($this->carol->email);
    $this->get(AppRecordResource::getUrl('edit', ['record' => $this->record]))->assertOk()->assertSee('Shortlist');
    $this->get(AppRecordResource::getUrl('create', ['collection' => 'applications']))->assertOk();
    $this->get(EntryResource::listUrl($this->jobs))->assertOk();
    // Records never open as entries, nor the other way round.
    $this->get(EntryResource::getUrl('index', ['collection' => 'applications']))->assertNotFound();
    $this->get(AppRecordResource::getUrl('index', ['collection' => 'jobs']))->assertNotFound();

    $this->flushSession();
    $this->actingAs(cmsUser('editor'))->get(AppRecordResource::listUrl($this->applications))->assertForbidden();
    $this->flushSession();
    $this->actingAs($this->carol)->get(AppRecordResource::listUrl($this->applications))->assertRedirect();

    setSetting(Features::APPS, 'false');
    $this->flushSession();
    $this->actingAs($this->admin)->get(AppRecordResource::listUrl($this->applications))->assertForbidden();
});

test('staff add, change, move and delete records', function () {
    // Choosing whose it is takes permission to see users.
    $this->actingAs(cmsUser('admin'));

    Livewire::withQueryParams(['collection' => 'applications'])->test(CreateRecord::class)
        ->fillForm(['values' => ['job' => $this->job->getKey(), 'name' => 'By phone', 'office_note' => 'Called'], 'owner_id' => $this->carol->getKey()])
        ->call('create')->assertHasNoFormErrors();
    $record = AppRecord::query()->latest('id')->first();
    expect($record->values['office_note'])->toBe('Called')->and($record->values['job'])->toBe([$this->job->getKey()])->and($record->user_id)->toBe($this->carol->getKey());

    Livewire::test(EditRecord::class, ['record' => $record->getKey()])
        ->fillForm(['values.name' => 'New name', 'uploads.cv' => [UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n%%EOF")]])
        ->call('save')->assertHasNoFormErrors();
    expect($record->fresh()->values['name'])->toBe('New name')->and($record->files()->count())->toBe(1);

    Livewire::test(EditRecord::class, ['record' => $record->getKey()])->callAction('move_shortlist');
    expect($record->fresh()->status)->toBe('shortlisted');

    Livewire::test(EditRecord::class, ['record' => $record->getKey()])->fillForm(['removed.cv' => true])->call('save')->assertHasNoFormErrors();
    expect($record->files()->count())->toBe(0);

    Livewire::test(EditRecord::class, ['record' => $record->getKey()])->callAction('delete');
    expect($record->fresh())->toBeNull();
});

test('a member\'s change while staff edit is not overwritten', function () {
    $this->actingAs($this->admin);
    $page = Livewire::test(EditRecord::class, ['record' => $this->record->getKey()]);
    app(Records::class)->update($this->carol, $this->record->fresh(), ['name' => 'By Carol'], [], 0);
    $page->fillForm(['values.name' => 'By staff'])->call('save')->assertNotified('Somebody changed this in the meantime');

    expect($this->record->fresh()->values['name'])->toBe('By Carol');
});

test('the list searches, filters and exports without formulas', function () {
    $other = applyFor(appMember('candidate'), $this->job, ['name' => '=cmd()']);
    $this->actingAs($this->admin);

    Livewire::withQueryParams(['collection' => 'applications'])->test(ListRecords::class)
        ->searchTable($this->carol->name)->assertCanSeeTableRecords([$this->record])->assertCanNotSeeTableRecords([$other])
        ->searchTable('')->filterTable('status', 'shortlisted')->assertCanNotSeeTableRecords([$this->record])
        ->resetTableFilters()->callAction('export')->assertFileDownloaded();

    ob_start();
    app(RecordExport::class)->download($this->applications, AppRecord::query())->sendContent();
    expect(ob_get_clean())->toContain("'=cmd()")->toContain($this->carol->email)->toContain('Baker');
});

test('the collection form keeps access rules, statuses and links', function () {
    $this->actingAs($this->admin);

    $before = $this->applications->fresh();
    Livewire::test(EditCollection::class, ['record' => $before->getKey()])->call('save')->assertHasNoFormErrors();
    expect($before->fresh()->app())->toEqual($before->app())->and($before->fresh()->fields())->toBe($before->fields());

    $to = (string) Str::uuid();
    Livewire::test(CreateCollection::class)
        ->fillForm([
            'kind' => 'record', 'name' => 'Bookings', 'singular' => 'Booking',
            'fields' => [(string) Str::uuid() => ['label' => 'Job', 'type' => 'relationship', 'target' => 'jobs', 'max' => 1, 'on_delete' => 'clear', 'public' => true]],
            'app' => [
                'access' => ['create' => ['members'], 'view' => ['owner']],
                'statuses' => [(string) Str::uuid() => ['label' => 'Asked'], (string) Str::uuid() => ['label' => 'Confirmed', 'locked' => true]],
                'moves' => [$to => ['label' => 'Confirm', 'to' => 'Confirmed', 'from' => ['Asked']]],
            ],
        ])->call('create')->assertHasNoErrors();
    $bookings = ContentCollection::query()->where('key', 'bookings')->sole();
    expect($bookings->kind)->toBe('record')->and($bookings->path)->toBeNull()
        ->and($bookings->app()['statuses'][1])->toBe(['key' => 'confirmed', 'label' => 'Confirmed', 'locked' => true])
        ->and($bookings->app()['moves'][0])->toBe(['key' => 'confirm', 'label' => 'Confirm', 'from' => ['asked'], 'to' => 'confirmed', 'by' => []]);

    Livewire::test(EditCollection::class, ['record' => $bookings->getKey()])->callAction('memberPage');
    $page = Page::query()->where('draft_slug', 'my-bookings')->sole();
    expect(array_column($page->draftVersion->get('blocks'), 'type'))->toBe(['record_detail', 'record_list', 'record_form']);
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->call('save')->assertHasNoFormErrors();
    expect($page->fresh()->draftVersion->get('visibility'))->toBe('signed_in');
});

test('a status in use cannot be removed, and the kind of a collection never changes', function () {
    $save = fn (array $data) => app(Collections::class)->update($this->admin, $this->applications->fresh(), ['name' => 'Applications', 'singular' => 'Application', 'fields' => $this->applications->fields()] + $data);
    $app = $this->applications->app();

    expect(fn () => $save(['app' => ['statuses' => array_slice($app['statuses'], 1), 'moves' => []] + $app]))->toThrow(ValidationException::class);
    $save(['kind' => 'content']);
    expect($this->applications->fresh()->kind)->toBe('record');
});

test('published content cannot link to records, or be deleted while something must keep it', function () {
    $define = fn (array $field) => app(Collections::class)->create($this->admin, ['name' => 'Offers', 'singular' => 'Offer', 'path' => 'offers', 'fields' => [['label' => 'Link', 'type' => 'relationship'] + $field]]);

    expect(fn () => $define(['target' => 'applications']))->toThrow(ValidationException::class)
        ->and(fn () => $define(['target' => 'gone']))->toThrow(ValidationException::class)
        ->and(fn () => $define(['target' => 'jobs', 'on_delete' => 'delete']))->toThrow(ValidationException::class);

    $offers = $define(['target' => 'jobs', 'on_delete' => 'block']);
    publishContent(Entry::class, entryInput($offers, 'Special', ['link' => [$this->job->getKey()]]));
    $this->get('/offers/special')->assertOk()->assertSee('Baker');
    $this->actingAs($this->admin);
    Livewire::test(EditEntry::class, ['record' => $this->job->getKey()])->callAction('trash')->assertNotified('It was not moved to the trash');
    expect($this->job->fresh()->trashed())->toBeFalse();
});

test('app roles, and giving them to members', function () {
    $this->actingAs($this->admin)->get(AppRoleResource::getUrl())->assertOk();
    Livewire::test(ManageAppRoles::class)->callAction('create', ['name' => 'Tutor', 'joinable' => false])->assertHasNoActionErrors();
    $tutor = AppRole::query()->where('key', 'tutor')->sole();

    $this->actingAs(cmsUser('admin'));
    $page = Livewire::test(EditUser::class, ['record' => $this->carol->getKey()])->callAction('appRoles', ['roles' => [$tutor->getKey()]])->assertHasNoActionErrors();
    expect($this->carol->appRoles()->pluck('key')->all())->toBe(['tutor']);

    $page->callAction('exportAppData')->assertFileDownloaded();
    $page->callAction('deleteAppData');
    expect($this->record->fresh())->toBeNull()->and($this->carol->fresh())->not->toBeNull();
});

test('staff give a job to an employer', function () {
    $this->actingAs(cmsUser('admin'));
    $bob = appMember('employer');
    Livewire::test(EditEntry::class, ['record' => $this->job->getKey()])->callAction('owner', ['author_id' => $bob->getKey()])->assertHasNoActionErrors();

    expect($this->job->fresh()->author_id)->toBe($bob->getKey());
});

test('pages become app screens in the editor, with blocks for some people', function () {
    $this->actingAs($this->admin);
    $block = (string) Str::uuid();
    Livewire::test(CreatePage::class)
        ->fillForm(['title' => 'Desk', 'slug' => 'desk', 'visibility' => 'signed_in', 'app_roles' => ['employer'], 'blocks' => [
            $block => ['type' => 'record_list', 'data' => ['collection' => 'applications', 'scope' => 'all', 'variant' => 'table', 'count' => 10, 'sort' => 'newest', 'field_keys' => ['job'], 'detail_url' => '/desk', 'settings' => ['audience' => 'role:employer']]],
        ]])
        ->call('create')->assertHasNoFormErrors();

    $version = Page::query()->where('draft_slug', 'desk')->sole()->draftVersion;
    expect($version->get('app_roles'))->toBe(['employer'])->and($version->get('blocks')[0]['settings'])->toBe(['audience' => 'role:employer'])
        ->and($version->get('blocks')[0]['data']['scope'])->toBe('all');
});

test('every app block can be saved after its collection is picked', function () {
    $this->actingAs($this->admin);

    foreach (['record_form' => [], 'record_list' => [], 'record_detail' => [], 'record_chart' => [], 'record_numbers' => ['items' => ['a' => ['label' => 'All', 'measure' => 'count', 'period' => 'month', 'date' => '_made']]]] as $type => $data) {
        $block = (string) Str::uuid();
        $page = Livewire::test(CreatePage::class)
            ->fillForm(['title' => 'Screen', 'slug' => "screen-{$block}", 'blocks' => [$block => ['type' => $type, 'data' => $data + app(BlockRegistry::class)->get($type)->defaults()]]]);
        $page->set("data.blocks.{$block}.data.collection", 'applications')->call('create')->assertHasNoFormErrors();
    }

    expect(Page::query()->where('draft_slug', 'like', 'screen-%')->count())->toBe(5);
});

test('the panel shows none of it while apps are off', function () {
    setSetting(Features::APPS, 'false');
    $this->actingAs($this->admin);
    $this->get(AppRoleResource::getUrl())->assertForbidden();
    Livewire::test(CreateCollection::class)->assertFormFieldIsHidden('kind')->assertDontSee('Who can do what');
});
