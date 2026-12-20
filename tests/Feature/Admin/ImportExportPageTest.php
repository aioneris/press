<?php

use App\Filament\Pages\ImportExport;
use App\Filament\Resources\PageResource\Pages\ListPages;
use App\Http\Middleware\LimitTemporaryUploads;
use App\Jobs\ExportWebsite;
use App\Models\Page;
use App\Services\Content\ContentDraftService;
use App\Services\Content\ContentPublisher;
use App\Services\Operations\HealthChecks;
use App\Services\Portability\SiteExporter;
use App\Services\Portability\SiteImporter;
use App\Templates\StarterTemplates;
use App\Templates\TemplateInstaller;
use Filament\Facades\Filament;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportLockedProperties\CannotUpdateLockedPropertyException;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    Storage::fake('public');
    Storage::fake('local');
    $this->admin = cmsUser('admin');
});

test('only super admins see the page', function () {
    $this->actingAs($this->admin)->get(ImportExport::getUrl())->assertOk()
        ->assertSee('Export')->assertSee('Import')
        // Templates are installed from Design › Website type, not here.
        ->assertDontSee('Starter templates')->assertDontSee('Use template');
});

test('other staff cannot open it', function () {
    $this->actingAs(cmsUser('administrator'))->get(ImportExport::getUrl())->assertForbidden();
});

test('an export is created, listed, downloaded and deleted', function () {
    $this->actingAs($this->admin);
    app(TemplateInstaller::class)->install($this->admin, app(StarterTemplates::class)->get('blog'));

    $page = Livewire::test(ImportExport::class)->callAction('export', ['with_media' => false])->assertNotified();
    $exports = $page->instance()->exports();

    expect($exports)->toHaveCount(1)
        ->and($exports[0]['name'])->toStartWith('press-by-c-export-')->toMatch(ExportWebsite::FILE_PATTERN);

    // Streamed from a route, not through Livewire, so size never matters.
    $this->get($exports[0]['url'])->assertDownload($exports[0]['name']);
    $page->call('deleteExport', $exports[0]['name']);
    expect($page->instance()->exports())->toBe([]);
    $this->get($exports[0]['url'])->assertNotFound();

    // Only export files can be fetched or deleted, never another path.
    $this->get(route('website-exports.download', ['name' => '.env']))->assertNotFound();
    Livewire::test(ImportExport::class)->call('deleteExport', '../../.env')->assertStatus(404);
});

test('an export that waits is shown, and can be called off', function () {
    config(['queue.default' => 'database']);
    Queue::fake();
    $this->actingAs($this->admin);

    $page = Livewire::test(ImportExport::class)->callAction('export', ['with_media' => false])
        ->assertSee('The whole website')->assertSee('Waiting to start')->assertSee($this->admin->name)->assertDontSee('No exports yet');
    $job = Queue::pushed(ExportWebsite::class)->sole();

    // While it is made, it cannot be called off.
    $note = ExportWebsite::UNFINISHED."/{$job->ticket}.json";
    Storage::disk('local')->put($note, json_encode(['state' => 'running', 'at' => now()->getTimestamp()] + Storage::disk('local')->json($note)));
    $page->call('forgetExport', $job->ticket)->assertSee('Being made');
    expect(ExportWebsite::unfinished())->toHaveCount(1);
    // Longer than it may take: nobody is making it any more.
    $this->travel(1)->hours();
    expect(ExportWebsite::unfinished()[0]['state'])->toBe('failed');
    $this->travelBack();

    app()->call([$job, 'handle']);
    expect(ExportWebsite::unfinished())->toBe([])->and($page->instance()->exports())->toHaveCount(1);

    $page->callAction('export', ['with_media' => false]);
    $second = Queue::pushed(ExportWebsite::class)->last();
    $page->call('forgetExport', $second->ticket)->assertDontSee('Waiting to start');
    app()->call([$second, 'handle']);
    expect($page->instance()->exports())->toHaveCount(1);

    // Never another file.
    $page->call('forgetExport', '../../.env')->assertOk();
});

test('an export that failed says so until it is removed', function () {
    config(['queue.default' => 'database']);
    Queue::fake();
    $this->actingAs($this->admin);
    ExportWebsite::begin($this->admin, false, ['design' => true]);
    $job = Queue::pushed(ExportWebsite::class)->sole();
    $job->failed(new RuntimeException('disk full'));

    Livewire::test(ImportExport::class)->assertSee('Chosen content')->assertSee('Failed')->assertDontSee('disk full')->call('forgetExport', $job->ticket)->assertSee('No exports yet');
});

test('the page says when exports would not get made', function () {
    $this->actingAs($this->admin);
    // Nothing waits when jobs run at once.
    Livewire::test(ImportExport::class)->assertDontSee('Exports may not get made');

    config(['queue.default' => 'database']);
    Queue::fake();
    Livewire::test(ImportExport::class)->assertSee('Exports may not get made')->assertSee('No job processed yet');

    Cache::forever(HealthChecks::SCHEDULER_HEARTBEAT, now()->toIso8601String());
    Cache::forever(HealthChecks::QUEUE_HEARTBEAT, now()->toIso8601String());
    ExportWebsite::begin($this->admin, false, null);
    Livewire::test(ImportExport::class)->assertDontSee('Exports may not get made');

    $this->travel(4)->minutes();
    Cache::forever(HealthChecks::SCHEDULER_HEARTBEAT, now()->toIso8601String());
    Livewire::test(ImportExport::class)->assertSee('Exports may not get made')->assertSee('has not started');
});

test('other staff cannot download an export', function () {
    app(TemplateInstaller::class)->install($this->admin, app(StarterTemplates::class)->get('blog'));
    $this->actingAs($this->admin);
    Livewire::test(ImportExport::class)->callAction('export', ['with_media' => false]);
    $url = Livewire::test(ImportExport::class)->instance()->exports()[0]['url'];

    auth()->logout();
    $this->get($url)->assertRedirect();
    $this->actingAs(cmsUser('administrator'))->get($url)->assertNotFound();
});

test('an upload is checked first and only then imported', function () {
    $this->actingAs($this->admin);
    app(TemplateInstaller::class)->install($this->admin, app(StarterTemplates::class)->get('portfolio'));
    $path = app(SiteExporter::class)->export($this->admin);
    $file = UploadedFile::fake()->createWithContent('site.zip', file_get_contents($path));
    @unlink($path);
    $pages = Page::query()->count();

    $page = Livewire::test(ImportExport::class)
        ->fillForm(['file' => $file, 'conflicts' => 'rename'])
        ->assertActionDisabled('import')
        ->call('checkImport')
        ->assertSet('report.ok', true)
        ->assertSet('report.dry_run', true)
        ->assertSee('Ready to import')
        ->assertSee('/about → /about-2');

    expect(Page::query()->count())->toBe($pages);

    $page->assertActionEnabled('import')->callAction('import')->assertNotified('Import finished');

    expect(Page::query()->count())->toBe($pages * 2);
});

test('a file that is not an export is explained, not crashed on', function () {
    $this->actingAs($this->admin);

    Livewire::test(ImportExport::class)
        ->fillForm(['file' => UploadedFile::fake()->createWithContent('site.zip', 'not a zip'), 'conflicts' => 'rename'])
        ->call('checkImport')
        ->assertSet('report.ok', false)
        ->assertSee('not a Press by C export');
});

test('the browser cannot mark an upload as checked', function () {
    $this->actingAs($this->admin);

    expect(fn () => Livewire::test(ImportExport::class)->set('report', ['ok' => true, 'dry_run' => true]))
        ->toThrow(CannotUpdateLockedPropertyException::class);
});

test('only super admins get the larger upload ceiling that website imports need', function (string $role, bool $raised) {
    $request = Request::create('/livewire/upload-file', 'POST');
    $request->setUserResolver(fn () => cmsUser($role));
    $default = config('livewire.temporary_file_upload.rules');

    (new LimitTemporaryUploads)->handle($request, fn () => response('ok'));

    expect(config('livewire.temporary_file_upload.rules'))
        ->toBe($raised ? ['required', 'file', 'max:'.LimitTemporaryUploads::IMPORT_MAX_KB] : $default)
        ->and($default)->toContain('max:12288');
})->with([
    'super admin' => ['admin', true],
    'administrator' => ['administrator', false],
    'editor' => ['editor', false],
]);

test('chosen pages are exported, and replace the ones here when uploaded', function () {
    $this->actingAs($this->admin);
    app(TemplateInstaller::class)->install($this->admin, app(StarterTemplates::class)->get('portfolio'));
    $about = Page::query()->where('published_slug', 'about')->sole();

    $screen = Livewire::test(ImportExport::class)
        ->callAction('export', ['what' => 'chosen', 'parts' => ['pages', 'design'], 'pages' => [$about->id], 'with_media' => true])
        ->assertHasNoActionErrors()->assertNotified();
    $name = $screen->instance()->exports()[0]['name'];
    expect($name)->toStartWith('press-by-c-pages-');

    $file = UploadedFile::fake()->createWithContent('pages.zip', Storage::disk('local')->get('exports/'.$name));
    $pages = Page::query()->count();
    $drafts = app(ContentDraftService::class);
    $drafts->saveDraft($this->admin, $about, [...$drafts->inputFromSnapshot($about->draftVersion->content), 'title' => 'Old about'], $about->lock_version);
    app(ContentPublisher::class)->publish($this->admin, $about->fresh());

    Livewire::test(ImportExport::class)
        // The default, so an import never leaves "about-2" copies behind unasked.
        ->assertSchemaStateSet(['conflicts' => SiteImporter::OVERWRITE])
        ->fillForm(['file' => $file])
        ->call('checkImport')
        ->assertSee('Will be replaced')
        ->assertSee('also has the design')
        ->callAction('import')->assertNotified('Import finished');

    expect(Page::query()->count())->toBe($pages)
        ->and($about->fresh()->publishedVersion->get('title'))->not->toBe('Old about');
});

test('pages are exported from the list by people who may export', function () {
    $this->actingAs($this->admin);
    app(TemplateInstaller::class)->install($this->admin, app(StarterTemplates::class)->get('portfolio'));
    $about = Page::query()->where('published_slug', 'about')->get();

    Livewire::test(ListPages::class)->searchTable('abou')->assertCanSeeTableRecords($about);
    Livewire::test(ListPages::class)->callTableBulkAction('export', $about)->assertNotified();
    expect(Livewire::test(ImportExport::class)->instance()->exports())->toHaveCount(1);

    $this->actingAs(cmsUser('administrator'));
    Livewire::test(ListPages::class)->assertTableBulkActionHidden('export');
});

test('the profile opens inside the admin, and the logo leads to the website', function () {
    $this->actingAs($this->admin)->get('/admin/profile')->assertOk()
        ->assertSee('fi-sidebar', false)->assertDontSee('fi-simple-layout', false)
        ->assertSee('Your details');

    expect(Filament::getPanel('admin')->getHomeUrl())->toBe(url('/'));
});
