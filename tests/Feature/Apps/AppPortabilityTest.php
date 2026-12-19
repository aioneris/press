<?php

use App\Models\AppRecord;
use App\Models\AppRole;
use App\Models\Automation;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\Page;
use App\Services\Automations\Automations;
use App\Services\Collections\Collections;
use App\Services\Content\ContentDraftService;
use App\Services\Content\ContentPublisher;
use App\Services\Portability\ExportFormat;
use App\Services\Portability\SiteExporter;
use App\Services\Portability\SiteImporter;
use App\Support\Features;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;

/*
| An app moves between websites: its roles, collections with their rules,
| member pages and published entries. Never its members or what they sent.
*/

beforeEach(function () {
    ['jobs' => $this->jobs, 'applications' => $this->applications] = jobBoard();
    $this->admin = cmsUser('admin');
    $this->files = [];
    $this->export = function (?array $only = null): string {
        return $this->files[] = app(SiteExporter::class)->export($this->admin, false, $only);
    };
    $this->read = function (string $path): array {
        $zip = new ZipArchive;
        $zip->open($path);
        $files = [json_decode($zip->getFromName('manifest.json'), true), json_decode($zip->getFromName('content.json'), true)];
        $zip->close();

        return $files;
    };
    $this->import = fn (string $path, array $options = []) => app(SiteImporter::class)->import($this->admin, $path, $options);
    $this->wipe = function (): void {
        foreach (['automations', 'collection_links', 'app_files', 'app_record_events', 'app_record_values', 'app_records', 'entry_values', 'media_references', 'audit_events', 'search_documents', 'redirects', 'pages', 'entries', 'content_collections', 'collection_schemas', 'content_versions', 'app_role_user', 'app_roles'] as $table) {
            DB::table($table)->delete();
        }
    };
});

afterEach(function () {
    array_map(unlink(...), array_filter($this->files, is_file(...)));
});

test('an app arrives whole on another website, without its members', function () {
    Storage::fake(config('cms.media.private_disk'));
    $alice = appMember('employer');
    $carol = appMember('candidate');
    $job = publishJob($alice);
    applyFor($carol, $job, ['name' => 'Carol Secret']);
    publishContent(Page::class, pageInput(['title' => 'Desk', 'slug' => 'desk', 'visibility' => 'signed_in', 'app_roles' => ['employer'], 'blocks' => [
        ['type' => 'record_list', 'data' => ['collection' => 'applications', 'scope' => 'all'], 'settings' => ['audience' => 'role:employer']],
    ]]), $this->admin);
    $app = $this->applications->fresh()->app();
    $fields = $this->applications->fields();

    $path = ($this->export)();
    [$manifest, $content] = ($this->read)($path);
    expect($manifest['version'])->toBe(ExportFormat::VERSION_WITH_APPS)
        ->and(json_encode($content))->not->toContain('Carol Secret')->not->toContain($carol->email)->not->toContain($alice->email)
        ->and($content['settings'][Features::APPS]['value'])->toBe('true');

    ($this->wipe)();
    setSetting(Features::APPS, 'false');
    expect(implode(' ', ($this->import)($path, ['dry_run' => true])['warnings']))->toContain('Apps are off on this website');
    $report = ($this->import)($path, ['settings' => true]);
    expect($report['errors'])->toBe([])->and($report['warnings'])->toBe([])
        ->and($report['created'])->toMatchArray(['app_roles' => 2, 'collections' => 2, 'entries' => 1, 'pages' => 1]);

    $applications = ContentCollection::query()->where('key', 'applications')->sole();
    expect($applications->kind)->toBe('record')->and($applications->app())->toEqual($app)->and($applications->fields())->toEqual($fields)
        ->and(AppRecord::query()->count())->toBe(0)
        ->and(AppRole::query()->pluck('joinable', 'key')->all())->toBe(['employer' => true, 'candidate' => true]);

    $desk = Page::query()->where('published_slug', 'desk')->sole();
    expect($desk->publishedVersion->get('visibility'))->toBe('signed_in')->and($desk->publishedVersion->get('app_roles'))->toBe(['employer'])
        ->and($desk->publishedVersion->get('blocks')[0]['settings'])->toBe(['audience' => 'role:employer']);
    $this->get('/desk')->assertRedirect();

    // Once more, over what is there: nothing to do.
    $again = ($this->import)($path, ['conflicts' => SiteImporter::OVERWRITE]);
    expect($again['updated'])->toBe([])->and($again['errors'])->toBe([]);
});

test('entries keep their links, also to each other and to what is not in the file', function () {
    $collections = app(Collections::class);
    $link = fn (string $target, array $more = []) => ['key' => 'link', 'label' => 'Link', 'type' => 'relationship', 'target' => $target, 'max' => 3] + $more;
    $cities = $collections->create($this->admin, ['name' => 'Cities', 'singular' => 'City', 'key' => 'cities', 'path' => 'cities', 'fields' => []]);
    $events = $collections->create($this->admin, ['name' => 'Events', 'singular' => 'Event', 'key' => 'events', 'path' => 'events', 'fields' => [$link('cities', ['required' => true])]]);
    // Cities link back to events, so neither collection can come first.
    $cities = $collections->update($this->admin, $cities, ['name' => 'Cities', 'singular' => 'City', 'path' => 'cities', 'fields' => [$link('events')]]);

    $lagos = publishContent(Entry::class, entryInput($cities, 'Lagos', []), $this->admin);
    $fair = publishContent(Entry::class, entryInput($events, 'Fair', ['link' => [$lagos->getKey()]]), $this->admin);
    $drafts = app(ContentDraftService::class);
    $drafts->saveDraft($this->admin, $lagos, ['values' => ['link' => [$fair->getKey()]]] + $drafts->inputFromSnapshot($lagos->draftVersion->content), $lagos->lock_version);
    app(ContentPublisher::class)->publish($this->admin, $lagos->fresh());

    $path = ($this->export)();
    $part = ($this->export)(['collections' => [$events->getKey()]]);
    [$manifest, $content] = ($this->read)($part);
    expect($manifest['version'])->toBe(ExportFormat::VERSION_WITH_APPS)
        ->and(array_column($content['collections'], 'key'))->toEqualCanonicalizing(['events', 'cities'])
        ->and(array_column($content['entries'], 'id'))->toBe([$fair->getKey()])
        ->and($content['linked']['entry'])->toBe([['id' => $lagos->getKey(), 'collection' => 'cities', 'slug' => 'lagos']]);

    ($this->wipe)();
    $report = ($this->import)($path);
    expect($report['errors'])->toBe([])->and($report['warnings'])->toBe([]);
    $find = fn (string $title) => Entry::query()->where('published_title', $title)->sole();
    expect($find('Fair')->publishedVersion->get('values'))->toBe(['link' => [$find('Lagos')->getKey()]])
        ->and($find('Lagos')->publishedVersion->get('values'))->toBe(['link' => [$find('Fair')->getKey()]]);
    $this->get('/cities/lagos')->assertOk()->assertSee('Fair');

    // Only the events, onto a website that has the cities.
    $report = ($this->import)($part);
    expect($report['errors'])->toBe([])->and(Entry::query()->latest('id')->first()->publishedVersion->get('values'))->toBe(['link' => [$find('Lagos')->getKey()]]);
});

test('importing over an app says when more people get in', function () {
    $path = ($this->export)();
    AppRole::query()->where('key', 'employer')->update(['joinable' => false]);
    app(Collections::class)->update($this->admin, $this->applications, ['name' => 'Applications', 'singular' => 'Application', 'fields' => $this->applications->fields(), 'app' => ['access' => ['view' => []]] + $this->applications->app()]);

    $kept = ($this->import)($path);
    expect($kept['reused'])->toMatchArray(['app_roles' => 2, 'collections' => 2])->and($this->applications->fresh()->app()['access']['view'])->toBe([]);

    $over = ($this->import)($path, ['conflicts' => SiteImporter::OVERWRITE]);
    expect($over['updated'])->toContain('App role “Employer”', 'Collection “Applications”')
        ->and(implode(' ', $over['warnings']))->toContain('Members can now take it themselves')->toContain('Who can see and change')
        ->and($this->applications->fresh()->app()['access']['view'])->toBe(['owner', 'linked:job']);
});

test('a collection of another kind with the same key is left alone', function () {
    $path = ($this->export)();
    ($this->wipe)();
    app(Collections::class)->create($this->admin, ['name' => 'Applications', 'singular' => 'Application', 'key' => 'applications', 'path' => 'applications', 'fields' => []]);

    $report = ($this->import)($path, ['conflicts' => SiteImporter::OVERWRITE]);
    expect(implode(' ', $report['warnings']))->toContain('Another kind of collection')
        ->and(ContentCollection::query()->where('key', 'applications')->sole()->kind)->toBe('content');
});

test('a chosen page brings the roles and collections it needs', function () {
    AppRole::query()->create(['name' => 'Unrelated', 'joinable' => true]);
    $page = publishContent(Page::class, pageInput(['slug' => 'apply', 'visibility' => 'signed_in', 'app_roles' => ['candidate'], 'blocks' => [['type' => 'record_form', 'data' => ['collection' => 'applications']]]]), $this->admin);
    [, $content] = ($this->read)(($this->export)(['pages' => [$page->getKey()]]));

    expect(array_column($content['collections'], 'key'))->toEqualCanonicalizing(['applications', 'jobs'])
        ->and(array_column($content['app_roles'], 'key'))->toBe(['employer', 'candidate'])->and($content['entries'])->toBe([]);
});

test('automations travel switched off, without the accounts they name', function () {
    Notification::fake();
    $automations = app(Automations::class);
    $page = publishContent(Page::class, pageInput(['title' => 'Desk', 'slug' => 'desk']), $this->admin);
    $tell = fn (string $message) => ['trigger' => ['type' => 'created'], 'actions' => [['type' => 'email', 'to' => ['owner', "staff:{$this->admin->getKey()}"], 'subject' => 'Hi', 'message' => $message, 'page_id' => $page->getKey()]]];
    $automation = $automations->create($this->admin, 'Tell them', $this->applications, $tell('Hello'));
    $automations->switchOn($this->admin, $automation);
    $automations->switchOn($this->admin, $automations->create($this->admin, 'Live', $this->jobs, ['trigger' => ['type' => 'published'], 'actions' => [['type' => 'email', 'to' => ['owner'], 'subject' => 'Live', 'message' => 'Live']]]));
    publishJob(appMember('employer'));
    Notification::fake();

    $path = ($this->export)();
    [$manifest, $content] = ($this->read)($path);
    expect($manifest['version'])->toBe(ExportFormat::VERSION_WITH_APPS)->and($content['automations'][0]['definition']['actions'][0])->toMatchArray(['to' => ['owner', 'staff'], 'page' => 'desk'])
        // Choosing a collection brings what happens in it.
        ->and(array_column(($this->read)(($this->export)(['collections' => [$this->applications->getKey()]]))[1]['automations'], 'name'))->toContain('Tell them');

    // Here already: left alone, and importing entries again writes to nobody.
    $report = ($this->import)($path);
    expect($report['reused']['automations'])->toBe(2)->and($automation->fresh()->isEnabled())->toBeTrue();
    $automations->update($this->admin, $automation->fresh(), 'Tell them', $tell('Changed here'));
    $report = ($this->import)($path, ['conflicts' => SiteImporter::OVERWRITE]);
    expect($report['errors'])->toBe([])->and($automation->fresh()->version->definition['actions'][0]['message'])->toBe('Hello')->and($automation->fresh()->isEnabled())->toBeFalse();
    Notification::assertNothingSent();

    ($this->wipe)();
    $report = ($this->import)($path);
    $arrived = Automation::query()->where('name', 'Tell them')->sole();
    expect($report['errors'])->toBe([])->and($report['created']['automations'])->toBe(2)->and(implode(' ', $report['warnings']))->toContain('for now that is you')->toContain('switched off')
        ->and($arrived->isEnabled())->toBeFalse()->and($arrived->version->definition['actions'][0])->toMatchArray(['to' => ['owner', "staff:{$this->admin->getKey()}"], 'page_id' => Page::query()->where('published_slug', 'desk')->sole()->getKey()]);
    Notification::assertNothingSent();
});
