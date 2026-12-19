<?php

use App\Enums\DraftStatus;
use App\Enums\MediaVisibility;
use App\Models\AppFile;
use App\Models\AppRecord;
use App\Models\AppRole;
use App\Models\Entry;
use App\Models\Media;
use App\Models\Page;
use App\Models\ReusableSection;
use App\Models\User;
use App\Services\Apps\FormTokens;
use App\Services\Apps\PlainRichText;
use App\Services\Collections\Collections;
use App\Services\Content\ContentPublisher;
use App\Services\Content\ContentWorkflowService;
use App\Services\Content\PreviewTokenService;
use App\Services\Content\ReusableSections;
use App\Services\Design\Navigation;
use App\Services\Media\MediaUploader;
use App\Services\Portability\SiteExporter;
use App\Services\Portability\SiteImporter;
use App\Support\Features;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Storage::fake(config('cms.media.public_disk'));
    Storage::fake(config('cms.media.private_disk'));
    ['jobs' => $this->jobs, 'applications' => $this->applications] = jobBoard();
    $this->alice = appMember('employer');
    $this->bob = appMember('employer');
    $this->carol = appMember('candidate');
    $this->job = publishJob($this->alice);
});

/**
 * A published section, such as a collection's entry page layout.
 *
 * @param  list<array<string, mixed>>  $blocks
 */
function publishSection(array $blocks): ReusableSection
{
    $sections = app(ReusableSections::class);
    $section = $sections->create($admin = cmsUser('administrator'), 'Job page', $blocks);

    return $sections->publish($admin, $section, $section->fresh()->lock_version);
}

/**
 * Send a form shown on a page.
 *
 * @param  array<string, mixed>  $values
 */
function sendAppForm(?User $user, array $form, array $values, array $more = [])
{
    $request = $user === null ? test() : test()->actingAs($user);

    return $request->post('/app-data/save', ['token' => $form['token'], 'values' => $values] + $more);
}

function formFor(?User $user, string $url, string $type = 'record_form'): ?array
{
    $response = ($user === null ? test() : test()->actingAs($user))->get($url)->assertOk();

    return shownBlock($response, $type)['form'] ?? null;
}

test('a candidate applies, and only they and the employer see it', function () {
    appPage([['type' => 'record_form', 'data' => ['collection' => 'applications']], ['type' => 'record_list', 'data' => ['collection' => 'applications', 'scope' => 'all', 'field_keys' => ['job', 'score']]]]);

    $form = formFor($this->carol, '/app');
    expect(array_column($form['fields'], 'key'))->toBe(['job', 'name', 'letter', 'cv'])
        ->and($form['fields'][0]['options'])->toBe([['value' => (string) $this->job->getKey(), 'label' => 'Baker']]);

    sendAppForm($this->carol, $form, ['job' => [(string) $this->job->getKey()], 'name' => 'Carol', 'letter' => "Hello\n\n- one\n- two", 'cv' => UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n%%EOF")])
        ->assertRedirect()->assertSessionHasNoErrors();

    $record = AppRecord::query()->sole();
    expect($record->user_id)->toBe($this->carol->getKey())->and($record->status)->toBe('received')->and($record->label)->toBe('Carol')
        ->and($record->values['letter']['content'][1]['type'])->toBe('bulletList')
        ->and(AppFile::query()->sole()->filename)->toBe('cv.pdf');

    $list = fn (?User $user) => shownBlock(($user === null ? $this : $this->actingAs($user))->get('/app')->assertOk(), 'record_list');
    expect($list($this->carol)['total'])->toBe(1)->and($list($this->carol)['items'][0]['fields'])->toHaveCount(1)
        ->and($list($this->alice)['total'])->toBe(1)
        ->and($list($this->bob)['total'])->toBe(0)
        ->and($list($this->bob)['items'])->toBe([]);

    auth()->logout();
    expect(shownBlock($this->get('/app')->assertOk(), 'record_list'))->toBeNull();
});

test('a form cannot be bent with other fields, another owner or a status', function () {
    appPage([['type' => 'record_form', 'data' => ['collection' => 'applications']]]);
    $form = formFor($this->carol, '/app');

    sendAppForm($this->carol, $form, ['job' => [$this->job->getKey()], 'name' => 'Carol', 'score' => 99, 'office_note' => 'x', 'cv' => 1, 'user_id' => $this->alice->getKey()], ['status' => 'shortlisted', 'user_id' => $this->alice->getKey()])
        ->assertSessionHasNoErrors();

    $record = AppRecord::query()->sole();
    expect($record->user_id)->toBe($this->carol->getKey())->and($record->status)->toBe('received')
        ->and($record->values)->not->toHaveKeys(['score', 'office_note'])->and($record->values['cv'])->toBeNull();
});

test('a required field left out of the request is still required', function () {
    appPage([['type' => 'record_form', 'data' => ['collection' => 'applications', 'field_keys' => ['letter']]]]);
    $form = formFor($this->carol, '/app');

    expect(array_column($form['fields'], 'key'))->toEqualCanonicalizing(['letter', 'job', 'name']);
    sendAppForm($this->carol, $form, ['letter' => 'Hi'])->assertSessionHasErrors(['values.job', 'values.name'])->assertSessionMissing('app_notice');
    expect(AppRecord::query()->count())->toBe(0);

    // The same form can be sent again once it is right, and only once.
    sendAppForm($this->carol, $form, ['job' => [$this->job->getKey()], 'name' => 'Carol'])->assertSessionHasNoErrors();
    sendAppForm($this->carol, $form, ['job' => [$this->job->getKey()], 'name' => 'Carol'])->assertSessionHasNoErrors();
    expect(AppRecord::query()->count())->toBe(1);
});

test('the form on a job page is about that job', function () {
    $section = publishSection([['type' => 'entry_fields', 'data' => []], ['type' => 'record_form', 'data' => ['collection' => 'applications']], ['type' => 'record_list', 'data' => ['collection' => 'applications', 'scope' => 'all', 'linked' => true]]]);
    $this->jobs->forceFill(['layout_section_id' => $section->getKey()])->save();
    $other = publishJob($this->bob, 'Driver');

    $form = formFor($this->carol, '/jobs/baker');
    expect(array_column($form['fields'], 'key'))->not->toContain('job');

    sendAppForm($this->carol, $form, ['name' => 'Carol', 'job' => [$other->getKey()]])->assertSessionHasNoErrors();
    expect(AppRecord::query()->sole()->values['job'])->toBe([$this->job->getKey()]);

    applyFor($this->carol, $other);
    expect(shownBlock($this->actingAs($this->carol)->get('/jobs/baker'), 'record_list')['total'])->toBe(1);

    // Guests are asked to sign in, and come back.
    auth()->logout();
    $notice = shownBlock($this->get('/jobs/baker')->assertOk(), 'record_form')['notice'];
    expect($notice['link']['url'])->toContain('/app-data/sign-in');
    $this->get($notice['link']['url'])->assertRedirect('/login');
    expect(session('url.intended'))->toEndWith('/jobs/baker');
});

test('signing in never leads off the website', function (string $to) {
    $this->get('/app-data/sign-in?to='.urlencode($to));
    expect(session('url.intended'))->toBeNull();
})->with(['//evil.example', 'https://evil.example', '/\\evil.example', "/a\nb"]);

test('tampered, old and other people\'s forms are refused', function () {
    appPage([['type' => 'record_form', 'data' => ['collection' => 'applications']]]);
    $form = formFor($this->carol, '/app');
    $values = ['job' => [$this->job->getKey()], 'name' => 'Carol'];

    sendAppForm($this->carol, ['token' => substr($form['token'], 0, -4).'AAAA'], $values)->assertSessionHasErrors('form');
    sendAppForm(appMember('candidate'), $form, $values)->assertSessionHasErrors('form');
    $this->travel(25)->hours();
    sendAppForm($this->carol, $form, $values)->assertSessionHasErrors('form');
    $this->travelBack();

    // The session ended while the form was open.
    auth()->logout();
    sendAppForm(null, $form, $values)->assertRedirect('/login');

    // Carol lost her role in the meantime.
    $this->carol->appRoles()->detach();
    sendAppForm($this->carol->fresh(), $form, $values)->assertForbidden();
    expect(AppRecord::query()->count())->toBe(0);
});

test('an item opens for the people who may see it, with what each can do', function () {
    $record = applyFor($this->carol, $this->job);
    appPage([['type' => 'record_detail', 'data' => ['collection' => 'applications']], ['type' => 'record_list', 'data' => ['collection' => 'applications', 'scope' => 'all']]]);
    $open = fn (User $user) => shownBlock($this->actingAs($user)->get("/app?applications={$record->getKey()}")->assertOk(), 'record_detail')['item'] ?? null;

    $carols = $open($this->carol);
    expect($carols['moves'])->toBe([])->and(array_column($carols['edit']['fields'], 'key'))->not->toContain('score')
        ->and($carols['delete_action'])->not->toBeNull()
        ->and(array_column($open($this->alice)['moves'], 'key'))->toBe(['shortlist', 'reject'])
        ->and(array_column($open($this->alice)['edit']['fields'], 'key'))->toContain('score')
        ->and($open($this->alice)['delete_action'])->toBeNull()
        ->and($open($this->bob))->toBeNull()
        ->and(shownBlock($this->actingAs($this->alice)->get('/app'), 'record_list')['items'][0]['url'])->toBe("/app?applications={$record->getKey()}");

    sendAppForm($this->alice, $open($this->alice)['edit'], ['job' => [$this->job->getKey()], 'name' => $this->carol->name, 'score' => '8.5'])->assertSessionHasNoErrors();
    expect($record->fresh()->values['score'])->toBe(8.5);

    $this->actingAs($this->alice)->post("/app-data/applications/{$record->getKey()}/move", ['move' => 'shortlist', 'lock_version' => 1])->assertSessionHasNoErrors();
    expect($record->fresh()->status)->toBe('shortlisted');
});

test('addresses typed by hand open nothing that is not theirs', function () {
    $record = applyFor($this->carol, $this->job);
    $url = "/app-data/applications/{$record->getKey()}";

    foreach ([$this->bob, appMember('candidate'), appMember()] as $stranger) {
        // Another browser: switching accounts in one session signs people out.
        $this->flushSession();
        $this->actingAs($stranger)->post("{$url}/move", ['move' => 'shortlist', 'lock_version' => 0])->assertNotFound();
        $this->actingAs($stranger)->delete($url)->assertNotFound();
    }

    $this->flushSession();
    $this->actingAs($this->alice)->delete($url)->assertForbidden();
    auth()->logout();
    $this->delete($url)->assertRedirect('/login');
    expect($record->fresh())->not->toBeNull();

    $this->flushSession();
    $this->actingAs($this->carol)->from("/app?applications={$record->getKey()}&x=1")->delete($url)->assertRedirect('/app?x=1');
    expect($record->fresh())->toBeNull();
});

test('two people editing at once: the second is told, and nothing is lost', function () {
    $record = applyFor($this->carol, $this->job);
    appPage([['type' => 'record_detail', 'data' => ['collection' => 'applications']]]);
    $url = "/app?applications={$record->getKey()}";
    $first = shownBlock($this->actingAs($this->carol)->get($url), 'record_detail')['item']['edit'];
    $second = shownBlock($this->actingAs($this->alice)->get($url), 'record_detail')['item']['edit'];
    $values = ['job' => [$this->job->getKey()]];

    sendAppForm($this->carol, $first, $values + ['name' => 'Carol new'])->assertSessionHasNoErrors();
    sendAppForm($this->alice, $second, $values + ['name' => 'Alice typed'])->assertSessionHasErrors('conflict');
    expect($record->fresh()->values['name'])->toBe('Carol new');
});

test('files open for the people who may see the record and field, and nobody else', function () {
    appPage([['type' => 'record_form', 'data' => ['collection' => 'applications']]]);
    $upload = UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n%%EOF");
    sendAppForm($this->carol, formFor($this->carol, '/app'), ['job' => [$this->job->getKey()], 'name' => 'Carol', 'cv' => $upload])->assertSessionHasNoErrors();
    $file = AppFile::query()->sole();

    $this->actingAs($this->carol)->get($file->url())->assertOk()->assertDownload('cv.pdf')->assertHeader('X-Content-Type-Options', 'nosniff');
    $this->actingAs($this->alice)->get($file->url())->assertOk();
    $this->actingAs($this->bob)->get($file->url())->assertNotFound();
    $this->actingAs(cmsUser('administrator'))->get($file->url())->assertOk();
    auth()->logout();
    $this->get($file->url())->assertNotFound();

    // Never in the media library, and gone with the record.
    expect(Media::query()->count())->toBe(0);
    $this->actingAs($this->carol)->delete("/app-data/applications/{$file->record_id}");
    Storage::disk($file->disk)->assertMissing($file->path);
});

test('bad files are refused and leave nothing behind', function () {
    appPage([['type' => 'record_form', 'data' => ['collection' => 'applications']]]);
    sendAppForm($this->carol, formFor($this->carol, '/app'), ['job' => [$this->job->getKey()], 'name' => 'Carol', 'cv' => UploadedFile::fake()->createWithContent('cv.pdf', '<?php echo 1;')])
        ->assertSessionHasErrors('values.cv');

    expect(AppRecord::query()->count())->toBe(0)->and(Storage::disk(config('cms.media.private_disk'))->allFiles())->toBe([]);
});

test('an employer submits a job, an editor publishes it, and later changes wait for approval', function () {
    appPage([['type' => 'record_detail', 'data' => ['collection' => 'jobs']], ['type' => 'record_list', 'data' => ['collection' => 'jobs']], ['type' => 'record_form', 'data' => ['collection' => 'jobs']]]);

    expect(shownBlock($this->actingAs($this->carol)->get('/app'), 'record_form'))->not->toHaveKey('form.token');
    $form = formFor($this->bob, '/app');
    expect(array_column($form['fields'], 'key'))->toBe(['title', 'summary', 'image', 'city', 'salary']);
    sendAppForm($this->bob, $form, ['title' => 'Night guard', 'summary' => 'Nights', 'city' => 'Kano', 'salary' => '1200.50'])->assertSessionHasNoErrors();

    /** @var Entry $entry */
    $entry = Entry::query()->where('draft_title', 'Night guard')->sole();
    expect($entry->isLive())->toBeFalse()->and($entry->draft_status)->toBe(DraftStatus::InReview)->and($entry->author_id)->toBe($this->bob->getKey())
        ->and($entry->draftVersion->get('values')['salary'])->toBe(120050);
    $this->get('/jobs/night-guard')->assertNotFound();

    $editor = cmsUser('editor');
    app(ContentPublisher::class)->publish($editor, $entry);
    $this->get('/jobs/night-guard')->assertOk();

    // A change stays off the website until somebody approves it.
    $url = "/app?jobs={$entry->getKey()}";
    $edit = shownBlock($this->actingAs($this->bob)->get($url), 'record_detail')['item'];
    expect($edit['status']['label'])->toBe('Live');
    sendAppForm($this->bob, $edit['edit'], ['title' => 'Day guard', 'city' => 'Kano'])->assertSessionHasNoErrors();
    expect($entry->fresh()->publishedVersion->get('title'))->toBe('Night guard')->and($entry->fresh()->draft_title)->toBe('Day guard')
        ->and(shownBlock($this->get('/app'), 'record_list')['items'][0]['status']['label'])->toContain('waiting for approval');

    app(ContentWorkflowService::class)->returnToDraft($editor, $entry->fresh(), 'Say what it pays.');
    expect(shownBlock($this->get($url), 'record_detail')['item']['note'])->toBe('Say what it pays.');
});

test('employers cannot open, change or take down each other\'s jobs', function () {
    appPage([['type' => 'record_detail', 'data' => ['collection' => 'jobs']]]);

    expect(shownBlock($this->actingAs($this->bob)->get("/app?jobs={$this->job->getKey()}"), 'record_detail')['item'])->toBeNull();
    $token = app(FormTokens::class)->seal(['collection' => 'jobs', 'item' => $this->job->getKey(), 'lock' => $this->job->lock_version, 'fields' => ['title', 'city']], $this->bob);
    sendAppForm($this->bob, ['token' => $token], ['title' => 'Mine now', 'city' => 'X'])->assertNotFound();
    $this->actingAs($this->bob)->delete("/app-data/jobs/{$this->job->getKey()}")->assertNotFound();

    $this->actingAs($this->alice)->delete("/app-data/jobs/{$this->job->getKey()}")->assertRedirect();
    $this->get('/jobs/baker')->assertNotFound();
    expect($this->job->fresh()->trashed())->toBeTrue();
});

test('app screens are for people who are signed in, with the right role', function () {
    appPage([['type' => 'rich_text', 'data' => ['content' => richText('Only inside')]]], 'employers', ['visibility' => 'signed_in', 'app_roles' => ['employer']]);

    $this->get('/employers')->assertRedirect('/login')->assertDontSee('Only inside');
    $this->actingAs($this->alice)->get('/employers')->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
    expect($this->get('/employers')->headers->get('Cache-Control'))->toContain('no-store');
    // A role they can take themselves leads to their account; otherwise it is closed.
    $this->actingAs($this->carol)->get('/employers')->assertRedirect('/account');
    AppRole::query()->update(['joinable' => false]);
    $this->actingAs($this->carol)->get('/employers')->assertForbidden();
    $this->actingAs(cmsUser('administrator'))->get('/employers')->assertOk();

    setSetting(Features::EMAIL_VERIFICATION, 'true');
    $this->markMailDeliveryTested();
    $this->alice->forceFill(['email_verified_at' => null])->save();
    expect($this->actingAs($this->alice->fresh())->get('/employers')->viewData('page')['component'])->toBe('auth/verify-email');

    $this->get('/sitemap.xml')->assertDontSee('/employers');
    expect(searchPaths('inside'))->toBe([]);

    setSetting(Features::APPS, 'false');
    $this->actingAs($this->bob)->get('/employers')->assertForbidden();
});

test('blocks for some people are never sent to others', function () {
    $block = fn (string $text, string $audience) => ['type' => 'rich_text', 'data' => ['content' => richText($text)], 'settings' => ['audience' => $audience]];
    appPage([
        ['type' => 'rich_text', 'data' => ['content' => richText('For all')]],
        $block('For guests', 'guests'), $block('For signed in', 'members'), $block('For employers', 'role:employer'),
        $block('For owners', 'owner'), $block('When shortlisted', 'status:shortlisted'),
        ['type' => 'record_detail', 'data' => ['collection' => 'applications']],
    ]);
    $record = applyFor($this->carol, $this->job);
    $record->forceFill(['status' => 'shortlisted'])->save();
    $texts = function (?User $user, string $query = ''): string {
        auth()->logout();
        $response = ($user === null ? $this : $this->actingAs($user))->get('/app'.$query)->assertOk();
        expect($response->headers->get('Cache-Control'))->toContain('no-store')->and($response->headers->has('X-Robots-Tag'))->toBeFalse();

        return $response->getContent();
    };

    expect($texts(null))->toContain('For all', 'For guests')->not->toContain('For signed in')->not->toContain('For employers')->not->toContain('For owners')
        ->and($texts($this->alice))->toContain('For signed in', 'For employers')->not->toContain('For guests')->not->toContain('When shortlisted')
        ->and($texts($this->carol, "?applications={$record->getKey()}"))->toContain('For owners', 'When shortlisted')->not->toContain('For employers')
        ->and($texts($this->alice, "?applications={$record->getKey()}"))->toContain('When shortlisted')->not->toContain('For owners')
        ->and($texts($this->bob, "?applications={$record->getKey()}"))->not->toContain('When shortlisted')
        ->and(searchPaths('employers'))->toBe([]);
});

test('menus show app screens only to people who can open them', function () {
    $page = appPage([['type' => 'spacer', 'data' => []]], 'employers', ['visibility' => 'signed_in', 'app_roles' => ['employer']]);
    $menu = ['items' => [['type' => 'page', 'target' => $page->getKey(), 'label' => 'My desk', 'url' => null, 'anchor' => null, 'new_tab' => false, 'children' => []]]];
    $navigation = fn (?User $user) => tap(app(Navigation::class), function () use ($user) {
        request()->setUserResolver(fn () => $user);
    });
    $load = function (?User $user) use ($navigation, $menu): int {
        $service = $navigation($user);
        (new ReflectionMethod($service, 'load'))->invoke($service, [$menu]);

        return count((new ReflectionMethod($service, 'items'))->invoke($service, $menu['items']));
    };

    expect($load(null))->toBe(0)->and($load($this->carol))->toBe(0)->and($load($this->alice))->toBe(1);
});

test('with apps off the website is as it was', function () {
    setSetting(Features::APPS, 'false');
    appPage([['type' => 'record_form', 'data' => ['collection' => 'applications']], ['type' => 'record_list', 'data' => ['collection' => 'applications']]]);

    expect($this->actingAs($this->carol)->get('/app')->assertOk()->viewData('page')['props']['page']['blocks'])->toBe([]);
    $this->post('/app-data/save', [])->assertNotFound();
    $this->get('/account')->assertNotFound();

    // The address is free for an ordinary page.
    publishContent(Page::class, pageInput(['title' => 'Account help', 'slug' => 'account']));
    $this->get('/account')->assertOk()->assertSee('Account help');
});

test('guests can send something where a collection lets everyone', function () {
    $bookings = app(Collections::class)->create(cmsUser('administrator'), [
        'name' => 'Bookings', 'singular' => 'Booking', 'key' => 'bookings', 'kind' => 'record', 'fields' => [['label' => 'Email', 'type' => 'email', 'required' => true]],
        'app' => ['access' => ['create' => ['everyone']]],
    ]);
    appPage([['type' => 'record_form', 'data' => ['collection' => 'bookings']]]);
    $form = formFor(null, '/app');

    sendAppForm(null, $form, ['email' => 'bot@example.com'])->assertSessionHasNoErrors(); // too quick for a person
    $this->travel(5)->seconds();
    sendAppForm(null, $form, ['email' => 'bot@example.com'], ['website_url' => 'x'])->assertSessionHasNoErrors();
    expect($bookings->records()->count())->toBe(0);
    sendAppForm(null, $form, ['email' => 'me@example.com'])->assertSessionHasNoErrors();
    expect($bookings->records()->sole()->user_id)->toBeNull();
});

test('sending something else with a form that was used already is refused, not thanked for', function () {
    appPage([['type' => 'record_form', 'data' => ['collection' => 'applications']]]);
    $form = formFor($this->carol, '/app');
    $values = ['job' => [$this->job->getKey()], 'name' => 'Carol'];

    sendAppForm($this->carol, $form, $values)->assertSessionHasNoErrors();
    sendAppForm($this->carol, $form, ['name' => 'Another'] + $values)->assertSessionHasErrors('form')->assertSessionMissing('app_notice');
    sendAppForm($this->carol, $form, $values + ['cv' => UploadedFile::fake()->createWithContent('cv.pdf', "%PDF-1.4\n%%EOF")])->assertSessionHasErrors('form');
    expect(AppRecord::query()->sole()->label)->toBe('Carol');
});

test('an unconfirmed account is checked for bots like a guest', function () {
    $access = ['create' => ['everyone'], 'view' => ['owner']];
    app(Collections::class)->update(cmsUser('administrator'), $this->applications, ['name' => 'Applications', 'singular' => 'Application', 'fields' => $this->applications->fields(), 'app' => ['access' => $access] + $this->applications->app()]);
    setSetting(Features::EMAIL_VERIFICATION, 'true');
    $this->markMailDeliveryTested();
    appPage([['type' => 'record_form', 'data' => ['collection' => 'applications']]]);
    $new = User::factory()->create(['email_verified_at' => null]);
    $form = formFor($new, '/app');
    $values = ['job' => [$this->job->getKey()], 'name' => 'Robot'];

    expect($form['guest'])->toBeTrue();
    $this->travel(5)->seconds();
    sendAppForm($new, $form, $values, ['website_url' => 'spam.example'])->assertSessionHasNoErrors();
    expect(AppRecord::query()->count())->toBe(0);
    sendAppForm($new, $form, $values)->assertSessionHasNoErrors();
    expect(AppRecord::query()->sole()->user_id)->toBeNull();
});

test('people can apply on the page of an unlisted job, and only there', function () {
    $layout = publishSection([['type' => 'record_form', 'data' => ['collection' => 'applications']]]);
    $this->jobs->forceFill(['layout_section_id' => $layout->getKey()])->save();
    appPage([['type' => 'record_form', 'data' => ['collection' => 'applications']], ['type' => 'record_list', 'data' => ['collection' => 'applications', 'field_keys' => ['job']]]]);
    $hidden = publishContent(Entry::class, entryInput($this->jobs->fresh(), 'Quiet job', ['city' => 'Lagos'], ['visibility' => 'unlisted']));

    $general = formFor($this->carol, '/app');
    expect(array_column($general['fields'][0]['options'], 'label'))->toBe(['Baker']);
    sendAppForm($this->carol, $general, ['job' => [$hidden->getKey()], 'name' => 'Carol'])->assertSessionHasErrors('values.job');

    sendAppForm($this->carol, formFor($this->carol, '/jobs/quiet-job'), ['name' => 'Carol'])->assertSessionHasNoErrors();
    expect(AppRecord::query()->sole()->values['job'])->toBe([$hidden->getKey()])
        ->and(shownBlock($this->get('/app'), 'record_list')['items'][0]['fields'][0]['links'][0]['label'])->toBe('Quiet job');

    $form = formFor($this->carol, '/jobs/quiet-job');
    app(ContentPublisher::class)->unpublish(cmsUser('administrator'), $hidden->fresh());
    sendAppForm($this->carol, $form, ['name' => 'Too late'])->assertSessionHasErrors('values.job');
});

test('a list takes the same number of queries however long it is', function () {
    appPage([['type' => 'record_list', 'data' => ['collection' => 'applications', 'field_keys' => ['job'], 'count' => 24]]]);
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->carol)->get('/app')->assertOk();

        return count(DB::getQueryLog());
    };
    applyFor($this->carol, $this->job);
    $count();
    $one = $count();
    foreach (range(1, 9) as $n) {
        applyFor($this->carol, $this->job, ['name' => "No {$n}"]);
    }

    expect($count())->toBe($one);
});

test('odd input is refused quietly and quickly', function () {
    appPage([['type' => 'record_form', 'data' => ['collection' => 'jobs']]]);
    sendAppForm($this->alice, formFor($this->alice, '/app'), ['title' => ['x'], 'summary' => ['x'], 'city' => 'Lagos'])->assertSessionHasErrors('values.title');

    $start = hrtime(true);
    PlainRichText::toDocument(str_repeat("a\n\n", 16000));
    expect((hrtime(true) - $start) / 1e6)->toBeLessThan(400);
});

test('signing out makes personal pages in the browser history unreadable', function () {
    appPage([['type' => 'record_list', 'data' => ['collection' => 'applications']]], 'desk', ['visibility' => 'signed_in']);
    expect($this->actingAs($this->carol)->get('/desk')->viewData('page')['encryptHistory'])->toBeTrue()
        ->and($this->post('/logout')->assertRedirect('/')->getSession()->get('inertia.clear_history'))->toBeTrue();
});

test('files on a job are private until an editor publishes it', function () {
    app(Collections::class)->update(cmsUser('administrator'), $this->jobs, ['name' => 'Jobs', 'singular' => 'Job', 'path' => 'jobs', 'app' => $this->jobs->app(), 'fields' => [...$this->jobs->fields(), ['key' => 'brief', 'label' => 'Brief', 'type' => 'file']]]);
    appPage([['type' => 'record_detail', 'data' => ['collection' => 'jobs']], ['type' => 'record_form', 'data' => ['collection' => 'jobs']]]);
    [$public, $private] = [Storage::disk(config('cms.media.public_disk')), Storage::disk(config('cms.media.private_disk'))];
    $pdf = fn (string $name) => UploadedFile::fake()->createWithContent("{$name}.pdf", "%PDF-1.4 {$name}\n%%EOF");
    sendAppForm($this->bob, formFor($this->bob, '/app'), ['title' => 'Cook', 'city' => 'Kano', 'image' => UploadedFile::fake()->image('cook.jpg', 60, 40), 'brief' => $pdf('brief')])->assertSessionHasNoErrors();

    expect(Media::query()->count())->toBe(2)->and($public->allFiles())->toBe([]);
    $entry = Entry::query()->where('draft_title', 'Cook')->sole();
    $brief = Media::query()->where('filename', 'brief.pdf')->sole();
    $private->assertExists($brief->path);
    $this->get("/media/private/{$brief->getKey()}")->assertForbidden();

    // Bob sees what he sent through a link that runs out, and so does somebody with a preview.
    $item = fn () => shownBlock($this->actingAs($this->bob)->get("/app?jobs={$entry->getKey()}"), 'record_detail')['item'];
    $url = collect($item()['fields'])->firstWhere('key', 'brief')['url'];
    expect($url)->toContain('signature=')->and(collect($item()['edit']['fields'])->firstWhere('key', 'brief')['file']['name'])->toBe('brief');
    $this->get($url)->assertOk();
    $this->travel(2)->hours();
    $this->get($url)->assertForbidden();

    $editor = cmsUser('editor');
    $token = app(PreviewTokenService::class)->create($editor, $entry)['token'];
    expect($this->get("/preview/{$token}")->assertOk()->inertiaProps('page.featured_image.url'))->toContain('signature=');

    // A publication that fails leaves them private.
    try {
        DB::transaction(function () use ($editor, $entry): void {
            app(ContentPublisher::class)->publish($editor, $entry->fresh());
            throw new RuntimeException('stop');
        });
    } catch (RuntimeException) {
    }
    expect($public->allFiles())->toBe([])->and($brief->fresh()->awaits_approval)->toBeTrue();
    $private->assertExists($brief->path);

    app(ContentPublisher::class)->publish($editor, $entry->fresh());
    expect($public->allFiles())->toHaveCount(2)->and($private->allFiles())->toBe([])
        ->and($brief->fresh())->awaits_approval->toBeFalse()->visibility->toBe(MediaVisibility::Public)
        ->and($this->get('/jobs/cook')->inertiaProps('page.featured_image.url'))->not->toContain('signature=');

    // A replacement waits again, and the live page keeps the approved one.
    sendAppForm($this->bob, $item()['edit'], ['title' => 'Cook', 'city' => 'Kano', 'brief' => $pdf('new')])->assertSessionHasNoErrors();
    expect($public->allFiles())->toHaveCount(2)->and(Media::query()->where('filename', 'new.pdf')->sole()->awaits_approval)->toBeTrue()
        ->and($entry->fresh()->publishedVersion->get('values')['brief'])->toBe($brief->getKey());
});

test('a file an editor made private stays private when content using it is published', function () {
    $media = app(MediaUploader::class)->upload($editor = cmsUser('administrator'), UploadedFile::fake()->image('own.jpg', 60, 40), MediaVisibility::Private);
    publishContent(Page::class, pageInput(['slug' => 'own', 'featured_image_id' => $media->getKey()]), $editor);

    expect($media->fresh()->visibility)->toBe(MediaVisibility::Private)->and($this->get('/own')->inertiaProps('page.featured_image'))->toBeNull();
});

test('waiting files stop a publication when they cannot be stored, and a schedule tries again', function () {
    appPage([['type' => 'record_form', 'data' => ['collection' => 'jobs']]]);
    sendAppForm($this->bob, formFor($this->bob, '/app'), ['title' => 'Cook', 'city' => 'Kano', 'image' => UploadedFile::fake()->image('cook.jpg', 60, 40)])->assertSessionHasNoErrors();
    $entry = Entry::query()->where('draft_title', 'Cook')->sole();
    $media = Media::query()->sole();
    $working = Storage::disk(config('cms.media.public_disk'));
    $broken = Mockery::mock($working)->makePartial();
    $broken->shouldReceive('put')->andReturn(false);
    Storage::set(config('cms.media.public_disk'), $broken);
    $publisher = app(ContentPublisher::class);

    expect(fn () => $publisher->publish(cmsUser('editor'), $entry->fresh()))->toThrow(ValidationException::class, 'could not be stored')
        ->and($entry->fresh()->isLive())->toBeFalse()->and($media->fresh()->awaits_approval)->toBeTrue();

    $publisher->schedule(cmsUser('editor'), $entry->fresh(), now()->addMinute());
    $this->travel(2)->minutes();
    expect($publisher->publishDue())->toBe(['published' => 0, 'failed' => 1])->and($entry->fresh()->scheduled_version_id)->not->toBeNull();

    Storage::set(config('cms.media.public_disk'), $working);
    expect($publisher->publishDue())->toBe(['published' => 1, 'failed' => 0])->and($media->fresh()->visibility)->toBe(MediaVisibility::Public);
    $working->assertExists($media->path);
});

test('a waiting file still waits on a website it is imported into', function () {
    appPage([['type' => 'record_form', 'data' => ['collection' => 'jobs']]]);
    sendAppForm($this->bob, formFor($this->bob, '/app'), ['title' => 'Cook', 'city' => 'Kano', 'image' => UploadedFile::fake()->image('cook.jpg', 60, 40)])->assertSessionHasNoErrors();
    $path = app(SiteExporter::class)->export($admin = cmsUser('admin'), true);

    try {
        DB::table('media_references')->delete();
        DB::table('media')->delete();
        app(SiteImporter::class)->import($admin, $path, []);
    } finally {
        unlink($path);
    }

    expect(Media::query()->sole())->awaits_approval->toBeTrue()->visibility->toBe(MediaVisibility::Private)
        ->and(Storage::disk(config('cms.media.public_disk'))->allFiles())->toBe([]);
});
