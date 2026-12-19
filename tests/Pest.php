<?php

use App\Models\AppRecord;
use App\Models\AppRole;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\Page;
use App\Models\Setting;
use App\Models\User;
use App\Models\VersionedModel;
use App\Services\Apps\Records;
use App\Services\Collections\Collections;
use App\Services\Content\ContentDraftService;
use App\Services\Content\ContentPublisher;
use App\Support\Features;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature', 'Browser');

// Browser tests fail fast instead of waiting long for a missing element.
pest()->browser()->timeout(10000);

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * A user holding one of the CMS roles created by the roles migration
 * ("administrator", "editor", "author") or the super admin role ("admin").
 */
function cmsUser(string $role): User
{
    $user = User::factory()->create();
    $user->syncRoles([$role]);

    return $user->fresh();
}

/**
 * Minimal rich text document containing one paragraph.
 *
 * @return array<string, mixed>
 */
function richText(string $text): array
{
    return [
        'type' => 'doc',
        'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => $text]]]],
    ];
}

/**
 * @return array<string, mixed>
 */
function pageInput(array $overrides = []): array
{
    return array_replace([
        'title' => 'About us',
        'slug' => 'about-us',
        'blocks' => [
            ['type' => 'hero', 'data' => ['heading' => 'Welcome']],
            ['type' => 'rich_text', 'data' => ['content' => richText('Hello world')]],
        ],
    ], $overrides);
}

/**
 * @return array<string, mixed>
 */
function postInput(array $overrides = []): array
{
    return array_replace([
        'title' => 'First post',
        'slug' => 'first-post',
        'excerpt' => 'A short summary.',
        'blocks' => [['type' => 'rich_text', 'data' => ['content' => richText('Post body')]]],
    ], $overrides);
}

/**
 * Create and immediately publish a page or post as an editor.
 *
 * @param  class-string<VersionedModel>  $class
 */
function publishContent(string $class, array $input, ?User $editor = null): VersionedModel
{
    $editor ??= cmsUser('editor');
    $content = app(ContentDraftService::class)->create($editor, $class, $input);
    app(ContentPublisher::class)->publish($editor, $content->fresh());

    return $content->fresh();
}

/**
 * A property collection at /directory/properties, with collections on.
 *
 * @param  array<string, mixed>  $overrides
 */
function propertyCollection(array $overrides = []): ContentCollection
{
    setSetting(Features::COLLECTIONS, 'true');

    return app(Collections::class)->create(cmsUser('administrator'), array_replace([
        'name' => 'Properties',
        'singular' => 'Property',
        'path' => 'directory/properties',
        'fields' => [
            ['label' => 'Price', 'type' => 'money', 'currency' => 'USD', 'filterable' => true, 'sortable' => true],
            ['label' => 'Bedrooms', 'type' => 'number', 'filterable' => true, 'sortable' => true],
            ['label' => 'City', 'type' => 'choice', 'filterable' => true, 'searchable' => true, 'options' => [['label' => 'Lagos'], ['label' => 'Port Harcourt']]],
            ['label' => 'Details', 'type' => 'rich_text', 'searchable' => true],
            ['label' => 'Owner phone', 'type' => 'text', 'public' => false, 'searchable' => true, 'filterable' => true, 'sortable' => true],
        ],
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $values
 * @param  array<string, mixed>  $overrides
 * @return array<string, mixed>
 */
function entryInput(ContentCollection $collection, string $title, array $values = [], array $overrides = []): array
{
    return array_replace(['collection_id' => $collection->getKey(), 'title' => $title, 'slug' => str($title)->slug()->value(), 'values' => $values], $overrides);
}

/**
 * Paths the website search finds.
 *
 * @return list<string>
 */
function searchPaths(string $words): array
{
    return array_map(
        fn (array $result) => (string) parse_url($result['url'], PHP_URL_PATH),
        test()->get('/search?q='.urlencode($words))->assertOk()->inertiaProps('results.data'),
    );
}

function setSetting(string $key, string $value): void
{
    Setting::updateOrCreate(['key' => $key], ['value' => $value, 'group' => str($key)->before('.')->value(), 'type' => 'string']);
}

/**
 * The signature PaystackBilling puts on a checkout it starts.
 *
 * @param  array<string, mixed>  $metadata
 */
function paystackSignature(string $reference, array $metadata): string
{
    return hash_hmac('sha256', implode('|', [
        'paystack-checkout', $reference, $metadata['user_id'], $metadata['price_id'],
        ($metadata['once'] ?? false) ? 'once' : 'recurring', $metadata['renews'] ?? '',
    ]), (string) config('app.key'));
}

/**
 * The proof app of App\Services\Apps: employers post jobs (published after
 * review), candidates apply, and each sees only what is theirs.
 *
 * @return array{jobs: ContentCollection, applications: ContentCollection}
 */
function jobBoard(): array
{
    setSetting(Features::COLLECTIONS, 'true');
    setSetting(Features::APPS, 'true');
    AppRole::query()->create(['name' => 'Employer', 'joinable' => true]);
    AppRole::query()->create(['name' => 'Candidate', 'joinable' => true]);

    $admin = cmsUser('administrator');
    $collections = app(Collections::class);

    $jobs = $collections->create($admin, [
        'name' => 'Jobs', 'singular' => 'Job', 'path' => 'jobs', 'key' => 'jobs',
        'fields' => [
            ['key' => 'city', 'label' => 'City', 'type' => 'text', 'required' => true, 'searchable' => true],
            ['key' => 'salary', 'label' => 'Salary', 'type' => 'money', 'currency' => 'USD', 'filterable' => true],
        ],
        'app' => ['access' => ['create' => ['role:employer'], 'update' => ['owner'], 'delete' => ['owner']]],
    ]);

    $fields = [
        ['key' => 'job', 'label' => 'Job', 'type' => 'relationship', 'target' => 'jobs', 'required' => true, 'on_delete' => 'clear'],
        ['key' => 'name', 'label' => 'Your name', 'type' => 'text', 'required' => true, 'searchable' => true],
        ['key' => 'letter', 'label' => 'Cover letter', 'type' => 'rich_text'],
        ['key' => 'cv', 'label' => 'CV', 'type' => 'file'],
        ['key' => 'score', 'label' => 'Score', 'type' => 'number', 'see' => ['linked:job'], 'change' => ['linked:job']],
        ['key' => 'office_note', 'label' => 'Office note', 'type' => 'text', 'public' => false],
    ];
    $applications = $collections->create($admin, [
        'name' => 'Applications', 'singular' => 'Application', 'key' => 'applications', 'kind' => 'record', 'fields' => $fields,
        'app' => [
            'access' => ['view' => ['owner', 'linked:job'], 'create' => ['role:candidate'], 'update' => ['owner', 'linked:job'], 'delete' => ['owner']],
            'statuses' => [['label' => 'Received'], ['label' => 'Shortlisted'], ['label' => 'Rejected', 'locked' => true]],
            'moves' => [
                ['label' => 'Shortlist', 'from' => ['received'], 'to' => 'shortlisted', 'by' => ['linked:job']],
                ['label' => 'Reject', 'to' => 'rejected', 'by' => ['linked:job']],
            ],
            'title_field' => 'name',
        ],
    ]);

    return ['jobs' => $jobs, 'applications' => $applications];
}

/**
 * A confirmed member of the website with app roles, such as "employer".
 */
function appMember(string ...$roles): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->appRoles()->attach(AppRole::query()->whereIn('key', $roles)->pluck('id'));

    return $user->fresh();
}

/**
 * A live job that belongs to an employer.
 *
 * @param  array<string, mixed>  $values
 */
function publishJob(User $employer, string $title = 'Baker', array $values = []): Entry
{
    $collection = ContentCollection::query()->where('key', 'jobs')->firstOrFail();

    /** @var Entry $job */
    $job = publishContent(Entry::class, entryInput($collection, $title, $values + ['city' => 'Lagos']));
    $job->forceFill(['author_id' => $employer->getKey()])->save();

    return $job->fresh();
}

/**
 * An application sent through the same service as the website's form.
 *
 * @param  array<string, mixed>  $values
 */
function applyFor(User $candidate, Entry $job, array $values = []): AppRecord
{
    $collection = ContentCollection::query()->with('schema')->where('key', 'applications')->firstOrFail();

    return app(Records::class)->create($candidate, $collection, $values + ['job' => [$job->getKey()], 'name' => $candidate->name]);
}

/**
 * A published page with these blocks.
 *
 * @param  list<array<string, mixed>>  $blocks
 * @param  array<string, mixed>  $input
 */
function appPage(array $blocks, string $slug = 'app', array $input = []): Page
{
    /** @var Page */
    return publishContent(Page::class, pageInput(['title' => 'App', 'slug' => $slug, 'blocks' => $blocks] + $input), cmsUser('administrator'));
}

/**
 * The data of the first block of a type on a page opened as somebody.
 *
 * @return array<string, mixed>|null
 */
function shownBlock(TestResponse $response, string $type): ?array
{
    return collect($response->viewData('page')['props']['page']['blocks'])->firstWhere('type', $type)['data'] ?? null;
}
