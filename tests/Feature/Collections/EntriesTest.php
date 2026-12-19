<?php

use App\Enums\MediaVisibility;
use App\Models\ContentVersion;
use App\Models\Entry;
use App\Models\Page;
use App\Models\Post;
use App\Models\Redirect;
use App\Models\SearchDocument;
use App\Services\Collections\Collections;
use App\Services\Content\ContentDraftService;
use App\Services\Content\ContentPublisher;
use App\Services\Content\PreviewTokenService;
use App\Services\Content\ReusableSections;
use App\Services\Media\MediaUploader;
use App\Services\Media\MediaUsage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->editor = cmsUser('editor');
    $this->admin = cmsUser('administrator');
    $this->homes = propertyCollection();
    $this->drafts = app(ContentDraftService::class);
    $this->publisher = app(ContentPublisher::class);

    $this->villa = publishContent(Entry::class, entryInput($this->homes, 'Sea View Villa', [
        'price' => 25000000, 'bedrooms' => 5, 'city' => 'lagos', 'details' => richText('A quiet garden.'), 'owner_phone' => '0800-SECRET',
    ], ['excerpt' => 'By the beach.']), $this->editor);
    $this->flat = publishContent(Entry::class, entryInput($this->homes, 'Town Flat', ['price' => 9000050, 'bedrooms' => 2, 'city' => 'port-harcourt']), $this->editor);
    $this->draft = $this->drafts->create($this->editor, Entry::class, entryInput($this->homes, 'Hidden House', ['price' => 100, 'bedrooms' => 9, 'city' => 'lagos']));
});

/**
 * @param  array<string, mixed>  $data
 */
function listPage(array $data = [], array $settings = [], string $slug = 'homes'): Page
{
    return publishContent(Page::class, pageInput(['title' => 'Homes', 'slug' => $slug, 'blocks' => [
        ['type' => 'collection_list', 'data' => ['collection' => 'properties', 'field_keys' => ['price', 'city'], ...$data], 'settings' => ['anchor' => 'homes', ...$settings]],
    ]]));
}

function listData(string $url): array
{
    return test()->get($url)->assertOk()->inertiaProps('page.blocks.0.data');
}

function titles(string $url): array
{
    return array_column(listData($url)['entries'], 'title');
}

function saveEntry(Entry $entry, array $values = [], array $overrides = [], bool $publish = true): Entry
{
    $entry = $entry->fresh();
    $snapshot = app(ContentDraftService::class)->inputFromSnapshot($entry->draftVersion->content);
    $input = [...$snapshot, 'values' => [...$snapshot['values'], ...$values], ...$overrides];
    app(ContentDraftService::class)->saveDraft(test()->editor, $entry, $input, $entry->lock_version);

    if ($publish) {
        app(ContentPublisher::class)->publish(test()->editor, $entry->fresh());
    }

    return $entry->fresh();
}

test('two published properties have pages and lists, and a draft has neither', function () {
    listPage();

    $this->get('/directory/properties/sea-view-villa')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('website/page')
        ->where('page.title', 'Sea View Villa')
        ->where('preview', false));
    $this->get('/directory/properties/town-flat')->assertOk();
    $this->get('/directory/properties/hidden-house')->assertNotFound();
    $this->get('/directory/properties/nothing')->assertNotFound();

    $data = listData('/homes');
    expect(array_column($data['entries'], 'title'))->toBe(['Town Flat', 'Sea View Villa'])
        ->and($data['total'])->toBe(2)
        ->and($data['entries'][1])->url->toBe('/directory/properties/sea-view-villa')->summary->toBe('By the beach.')
        ->and(array_column($data['entries'][1]['fields'], 'text', 'label'))->toBe(['Price' => '$250,000', 'City' => 'Lagos'])
        ->and($data['entries'][0]['fields'][0]['text'])->toBe('$90,000.50');
});

test('an entry page has metadata and a trail of pages', function () {
    publishContent(Page::class, pageInput(['title' => 'Directory', 'slug' => 'directory']));
    $html = $this->get('/directory/properties/sea-view-villa')->assertOk()->getContent();

    expect($html)->toContain('<title inertia>Sea View Villa')
        ->toContain('<meta name="description" content="By the beach.">')
        ->toContain('<link rel="canonical" href="'.url('/directory/properties/sea-view-villa').'">')
        ->toContain('"@type":"BreadcrumbList"')
        ->toContain('"name":"Directory"');
});

test('private fields never reach visitors', function () {
    listPage(['field_keys' => ['price', 'owner_phone'], 'search' => true, 'filter_keys' => ['owner_phone', 'city'], 'sort_choice' => true]);

    foreach (['/directory/properties/sea-view-villa', '/homes', '/search?q=0800'] as $url) {
        expect($this->get($url)->getContent())->not->toContain('SECRET')->not->toContain('owner_phone');
    }

    expect(titles('/homes?homes_q=secret'))->toBe([])
        ->and(array_column(listData('/homes')['controls']['filters'], 'key'))->toBe(['city'])
        // A filter or order that is not offered changes nothing.
        ->and(titles('/homes?homes_owner_phone=0800-SECRET&homes_sort=owner_phone:asc'))->toBe(['Town Flat', 'Sea View Villa']);
    $this->assertDatabaseMissing('entry_values', ['field_key' => 'owner_phone']);
});

test('lists can be searched, filtered, sorted and paged', function () {
    listPage(['search' => true, 'filter_keys' => ['price', 'city', 'bedrooms'], 'sort_choice' => true, 'paginate' => true, 'count' => 1]);

    expect(titles('/homes?homes_q=garden'))->toBe(['Sea View Villa'])
        ->and(titles('/homes?homes_q=harcourt'))->toBe(['Town Flat'])
        ->and(titles('/homes?homes_q=100%25'))->toBe([])
        ->and(titles('/homes?homes_city=lagos'))->toBe(['Sea View Villa'])
        ->and(titles('/homes?homes_price_min=90000.50&homes_price_max=100000'))->toBe(['Town Flat'])
        ->and(titles('/homes?homes_bedrooms_min=3'))->toBe(['Sea View Villa'])
        ->and(titles('/homes?homes_sort=price:asc'))->toBe(['Town Flat'])
        ->and(titles('/homes?homes_sort=price:desc'))->toBe(['Sea View Villa'])
        ->and(titles('/homes?homes_page=2'))->toBe(['Sea View Villa'])
        ->and(listData('/homes?homes_page=2')['pages'])->toBe(['current' => 2, 'last' => 2])
        ->and(titles('/homes?homes_page=99'))->toBe(['Sea View Villa'])
        // Nonsense is ignored instead of failing.
        ->and(titles('/homes?homes_city=atlantis&homes_price_min=abc&homes_sort=drop&homes_page=x&homes_q[]=1'))->toBe(['Town Flat'])
        ->and(listData('/homes?homes_city=lagos&homes_bedrooms_min=6'))->entries->toBe([])->filtered->toBeTrue()->total->toBe(0);
});

test('two lists on a page keep their own controls', function () {
    publishContent(Page::class, pageInput(['slug' => 'both', 'blocks' => [
        ['type' => 'collection_list', 'data' => ['collection' => 'properties', 'search' => true], 'settings' => ['anchor' => 'first']],
        ['type' => 'collection_list', 'data' => ['collection' => 'properties', 'search' => true]],
    ]]));

    $blocks = $this->get('/both?first_q=villa')->inertiaProps('page.blocks');
    expect(array_column($blocks[0]['data']['entries'], 'title'))->toBe(['Sea View Villa'])
        ->and($blocks[1]['data']['entries'])->toHaveCount(2)
        ->and($blocks[0]['data']['param'])->toBe('first_')->not->toBe($blocks[1]['data']['param']);
});

test('entries without a value come last, whichever way a list is sorted', function () {
    publishContent(Entry::class, entryInput($this->homes, 'No Price'), $this->editor);
    listPage(['sort_choice' => true]);

    expect(titles('/homes?homes_sort=price:asc'))->toBe(['Town Flat', 'Sea View Villa', 'No Price'])
        ->and(titles('/homes?homes_sort=price:desc'))->toBe(['Sea View Villa', 'Town Flat', 'No Price']);
});

test('a changed price stays hidden until it is published', function () {
    listPage(['sort_choice' => true, 'filter_keys' => ['price']]);
    saveEntry($this->villa, ['price' => 100000], publish: false);

    expect($this->get('/directory/properties/sea-view-villa')->getContent())->toContain('$250,000')->not->toContain('$1,000')
        ->and(titles('/homes?homes_price_max=2000'))->toBe([]);

    $this->publisher->publish($this->editor, $this->villa->fresh());

    expect($this->get('/directory/properties/sea-view-villa')->getContent())->toContain('$1,000')
        ->and(titles('/homes?homes_price_max=2000'))->toBe(['Sea View Villa']);
});

test('a scheduled change is published on time', function () {
    saveEntry($this->villa, ['price' => 30000000], publish: false);
    $this->publisher->schedule($this->editor, $this->villa->fresh(), now()->addHour());

    $this->artisan('content:publish-scheduled');
    expect($this->villa->fresh()->publishedVersion->get('values')['price'])->toBe(25000000);

    $this->travel(61)->minutes();
    $this->artisan('content:publish-scheduled')->assertSuccessful();

    expect($this->villa->fresh()->publishedVersion->get('values')['price'])->toBe(30000000);
    $this->assertDatabaseHas('entry_values', ['entry_id' => $this->villa->id, 'field_key' => 'price', 'number_value' => 30000000]);
});

test('unpublishing takes an entry out of lists, counts, search, the sitemap and its address', function () {
    listPage();
    $path = '/directory/properties/sea-view-villa';
    expect($this->get('/sitemap.xml')->getContent())->toContain(url($path))
        ->and(searchPaths('garden'))->toBe([$path]);

    $this->publisher->unpublish($this->editor, $this->villa->fresh());

    $this->get($path)->assertNotFound();
    expect(listData('/homes'))->total->toBe(1)
        ->and(searchPaths('garden'))->toBe([])
        ->and($this->get('/sitemap.xml')->getContent())->not->toContain(url($path))
        ->and(DB::table('entry_values')->where('entry_id', $this->villa->id)->count())->toBe(0);
});

test('entries are found by the website search and stay there after a rebuild', function () {
    expect(searchPaths('quiet garden'))->toBe(['/directory/properties/sea-view-villa']);

    $this->artisan('cms:search-index')->assertSuccessful();

    expect(searchPaths('quiet garden'))->toBe(['/directory/properties/sea-view-villa'])
        ->and(SearchDocument::query()->where('content_type', 'entry')->count())->toBe(2);
});

test('renaming an entry redirects the old address and leaves other redirects alone', function () {
    Redirect::query()->forceCreate(['source_path' => '/sea-view-villa', 'destination' => '/somewhere', 'status_code' => 301, 'is_enabled' => true]);
    $other = Redirect::query()->count();

    saveEntry($this->villa, overrides: ['slug' => 'ocean-villa']);

    $this->get('/directory/properties/sea-view-villa')->assertRedirect('/directory/properties/ocean-villa')->assertStatus(301);
    $this->get('/sea-view-villa')->assertRedirect('/somewhere');
    $this->get('/directory/properties/ocean-villa')->assertOk();
    expect(Redirect::query()->count())->toBe($other + 1);

    // Back to the old name: no loop.
    saveEntry($this->villa, overrides: ['slug' => 'sea-view-villa']);
    $this->get('/directory/properties/sea-view-villa')->assertOk();
    $this->get('/directory/properties/ocean-villa')->assertRedirect('/directory/properties/sea-view-villa');
});

test('two collections can use the same slug, one collection cannot', function () {
    $jobs = propertyCollection(['name' => 'Jobs', 'singular' => 'Job', 'path' => 'jobs', 'fields' => []]);
    publishContent(Entry::class, entryInput($jobs, 'Town Flat'), $this->editor);

    $this->get('/jobs/town-flat')->assertOk();
    expect(fn () => $this->drafts->create($this->editor, Entry::class, entryInput($this->homes, 'Town Flat')))->toThrow(ValidationException::class);
});

test('values are checked against the fields', function (array $values, string $error) {
    try {
        $this->drafts->create($this->editor, Entry::class, entryInput($this->homes, 'Bad', $values));
        $this->fail('The entry was saved.');
    } catch (ValidationException $e) {
        expect(array_keys($e->errors()))->toContain($error);
    }
})->with([
    'a choice that does not exist' => [['city' => 'atlantis'], 'values.city'],
    'words as a number' => [['bedrooms' => 'many'], 'values.bedrooms'],
    'a negative price' => [['price' => -1], 'values.price'],
    'a field that does not exist' => [['colour' => 'red'], 'values'],
    'unsafe formatted text' => [['details' => ['type' => 'doc', 'content' => [['type' => 'script', 'content' => [['type' => 'text', 'text' => 'alert(1)']]]]]], 'values.details'],
]);

test('an entry cannot move to another collection', function () {
    $jobs = propertyCollection(['name' => 'Jobs', 'path' => 'jobs', 'fields' => []]);

    expect(fn () => saveEntry($this->villa, overrides: ['collection_id' => $jobs->id, 'values' => []]))->toThrow(Exception::class)
        ->and($this->villa->fresh()->collection_id)->toBe($this->homes->id);
});

test('pages win over entries, and neither can take the other’s address', function () {
    expect(fn () => publishContent(Page::class, pageInput(['slug' => 'directory/properties/town-flat'])))->toThrow(ValidationException::class);

    publishContent(Page::class, pageInput(['title' => 'About homes', 'slug' => 'directory/properties/about']));
    $this->get('/directory/properties/about')->assertOk()->assertInertia(fn (Assert $page) => $page->where('page.title', 'About homes'));
    expect(fn () => publishContent(Entry::class, entryInput($this->homes, 'About')))->toThrow(ValidationException::class);
});

test('a protected entry asks for its password and stays out of lists', function () {
    listPage();
    saveEntry($this->villa, overrides: ['visibility' => 'password', 'password' => 'open-sesame']);

    $path = '/directory/properties/sea-view-villa';
    expect($this->get($path)->getContent())->not->toContain('quiet garden')->not->toContain('250,000')
        ->and(titles('/homes'))->toBe(['Town Flat'])
        ->and(searchPaths('garden'))->toBe([]);

    $this->from($path)->post('/unlock/entry/'.$this->villa->id, ['password' => 'wrong'])->assertSessionHasErrors('password');
    $this->from($path)->post('/unlock/entry/'.$this->villa->id, ['password' => 'open-sesame'])->assertRedirect();
    expect($this->get($path)->assertOk()->getContent())->toContain('quiet garden');
});

test('a preview link shows the draft of an entry', function () {
    $token = app(PreviewTokenService::class)->create($this->editor, $this->draft->fresh())['token'];

    $this->get(route('website.preview', $token))->assertOk()->assertInertia(fn (Assert $page) => $page->where('page.title', 'Hidden House')->where('preview', true));
});

test('an earlier version can be brought back', function () {
    $old = $this->villa->published_version_id;
    saveEntry($this->villa, ['price' => 1]);

    $this->drafts->restoreRevision($this->editor, $this->villa->fresh(), ContentVersion::findOrFail($old), $this->villa->fresh()->lock_version);
    expect($this->villa->fresh()->draftVersion->get('values')['price'])->toBe(25000000);
});

test('pictures in fields count as used, and private ones are never shown', function () {
    Storage::fake('public');
    Storage::fake('local');
    $homes = propertyCollection(['name' => 'Lodges', 'path' => 'lodges', 'fields' => [['label' => 'Photo', 'type' => 'image'], ['label' => 'Plan', 'type' => 'file']]]);
    $media = app(MediaUploader::class);
    $photo = $media->upload($this->editor, UploadedFile::fake()->image('lodge.jpg', 600, 400), MediaVisibility::Public, 'Lodge');
    $hidden = $media->upload($this->editor, UploadedFile::fake()->image('hidden.jpg', 601, 401), MediaVisibility::Private, 'Hidden');

    $lodge = publishContent(Entry::class, entryInput($homes, 'Lodge', ['photo' => $photo->id]), $this->editor);

    $this->assertDatabaseHas('media_references', ['media_id' => $photo->id]);
    expect(app(MediaUsage::class)->for($photo))->not->toBeEmpty()
        ->and(json_encode($this->get('/lodges/lodge')->inertiaProps('page.blocks')))->toContain('"key":"photo"')
        ->and($lodge->isLive())->toBeTrue();

    publishContent(Entry::class, entryInput($homes, 'Cabin', ['photo' => $hidden->id]), $this->editor);
    expect(json_encode($this->get('/lodges/cabin')->assertOk()->inertiaProps('page.blocks')))->not->toContain('"key":"photo"');
});

test('a layout fills each entry’s values in and escapes them', function () {
    saveEntry($this->villa, overrides: ['title' => '<b>Villa</b> & "Sons"']);
    $sections = app(ReusableSections::class);
    $layout = app(Collections::class)->ensureLayout($this->admin, $this->homes);
    $section = $sections->saveDraft($this->admin, $layout, $layout->name, [
        ['type' => 'hero', 'data' => ['heading' => '{{title}}', 'subheading' => 'From {{ price }} in {{city|somewhere}}, {{owner_phone|no phone}}', 'buttons' => [['label' => 'Ask', 'url' => '/contact?about={{title}}', 'style' => 'primary']]]],
        ['type' => 'rich_text', 'data' => ['content' => richText('About {{title}}: {{nothing|no more}}')]],
        ['type' => 'entry_fields', 'data' => ['field_keys' => ['bedrooms', 'owner_phone']]],
    ], $layout->lock_version);

    // Until it is published, entries keep the plain layout.
    expect($this->get('/directory/properties/sea-view-villa')->getContent())->not->toContain('no phone');
    $sections->publish($this->admin, $section, $section->lock_version);

    $response = $this->get('/directory/properties/sea-view-villa')->assertOk();
    $blocks = $response->inertiaProps('page.blocks');
    expect($blocks[0]['data']['heading'])->toBe('<b>Villa</b> & "Sons"')
        ->and($blocks[0]['data']['subheading'])->toBe('From $250,000 in Lagos, no phone')
        ->and($blocks[0]['data']['buttons'][0]['url'])->toBe('/contact?about='.rawurlencode('<b>Villa</b> & "Sons"'))
        ->and($blocks[1]['data']['html'])->toBe('<p>About &lt;b&gt;Villa&lt;/b&gt; &amp; &quot;Sons&quot;: no more</p>')
        ->and(array_column($blocks[2]['data']['fields'], 'text', 'key'))->toBe(['bedrooms' => '5'])
        ->and($response->getContent())->not->toContain('SECRET');
    expect($this->get('/directory/properties/town-flat')->inertiaProps('page.blocks.0.data.subheading'))->toBe('From $90,000.50 in Port Harcourt, no phone');
});

test('previewing a layout shows it with an entry', function () {
    $layout = app(Collections::class)->ensureLayout($this->admin, $this->homes);

    $this->actingAs($this->admin)->get('/section-preview/'.$layout->id.'?entry='.$this->villa->id)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->where('entry', 'Sea View Villa'));
});

test('a list on an entry’s own page leaves that entry out', function () {
    $layout = app(Collections::class)->ensureLayout($this->admin, $this->homes);
    $sections = app(ReusableSections::class);
    $section = $sections->saveDraft($this->admin, $layout, $layout->name, [['type' => 'collection_list', 'data' => ['collection' => 'properties']]], $layout->lock_version);
    $sections->publish($this->admin, $section, $section->lock_version);

    expect(array_column($this->get('/directory/properties/town-flat')->inertiaProps('page.blocks.0.data.entries'), 'title'))->toBe(['Sea View Villa']);
});

test('breadcrumbs link to pages visitors can open and skip the others', function () {
    publishContent(Page::class, pageInput(['title' => 'Directory', 'slug' => 'directory']));
    $page = publishContent(Page::class, pageInput(['title' => 'Deep', 'slug' => 'directory/missing/deep', 'blocks' => [['type' => 'breadcrumbs', 'data' => []]]]));

    expect($this->get('/'.$page->published_slug)->inertiaProps('page.blocks.0.data.items'))->toBe([
        ['name' => 'Home', 'url' => '/'],
        ['name' => 'Directory', 'url' => '/directory'],
        ['name' => 'Deep', 'url' => null],
    ]);
});

test('turning collections off hides everything and keeps the content', function () {
    listPage();
    setSetting('features.collections', 'false');

    $this->get('/directory/properties/sea-view-villa')->assertNotFound();
    expect($this->get('/homes')->assertOk()->inertiaProps('page.blocks'))->toBe([])
        ->and($this->get('/sitemap.xml')->getContent())->not->toContain('sea-view-villa')
        ->and(searchPaths('garden'))->toBe([]);
    $this->actingAs($this->admin)->get('/admin/entries')->assertForbidden();
    $this->get('/admin/collections')->assertForbidden();

    setSetting('features.collections', 'true');
    $this->get('/directory/properties/sea-view-villa')->assertOk();
    expect(titles('/homes'))->toHaveCount(2);
});

test('pages and posts with the same words are untouched', function () {
    publishContent(Post::class, postInput(['slug' => 'sea-view-villa']), $this->editor);
    publishContent(Page::class, pageInput(['slug' => 'sea-view-villa']), $this->editor);

    $this->publisher->unpublish($this->editor, $this->villa->fresh());

    $this->get('/blog/sea-view-villa')->assertOk();
    $this->get('/sea-view-villa')->assertOk();
});
