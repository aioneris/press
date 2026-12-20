<?php

use App\Filament\Content\ContentEditor;
use App\Models\Category;
use App\Models\Page;
use App\Models\Post;
use App\Models\SearchDocument;
use App\Models\SubscriptionPlan;
use App\Services\Content\ContentDraftService;
use App\Services\Content\ContentPublisher;
use App\Services\Search\SearchIndex;
use App\Services\Website\Homepage;
use App\Support\Features;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function () {
    $this->editor = cmsUser('editor');
});

/**
 * @return list<string>
 */
function searchTitles(string $query): array
{
    $titles = [];

    test()->get('/search?q='.urlencode($query))->assertOk()->assertInertia(function (Assert $page) use (&$titles) {
        $titles = array_column($page->toArray()['props']['results']['data'], 'title');
    });

    return $titles;
}

test('search finds live public pages and posts by title, excerpt, text and category', function () {
    $news = Category::create(['name' => 'Gardening', 'slug' => 'gardening']);
    publishContent(Page::class, pageInput(['title' => 'Our tomatoes', 'slug' => 'tomatoes']), $this->editor);
    publishContent(Post::class, postInput(['title' => 'Spring notes', 'slug' => 'spring', 'excerpt' => 'Planting tomatoes early.']), $this->editor);
    publishContent(Post::class, postInput(['title' => 'Body only', 'slug' => 'body', 'blocks' => [['type' => 'rich_text', 'data' => ['content' => richText('Heirloom tomatoes grow tall.')]]]]), $this->editor);
    publishContent(Post::class, postInput(['title' => 'Sheds', 'slug' => 'sheds', 'category_ids' => [$news->id]]), $this->editor);

    expect(searchTitles('tomatoes'))->toBe(['Our tomatoes', 'Body only', 'Spring notes'])
        ->and(searchTitles('gardening'))->toBe(['Sheds'])
        ->and(searchTitles('heirloom TALL'))->toBe(['Body only'])
        ->and(searchTitles('tomatoes sheds'))->toBe([]);
});

test('search never shows drafts, restricted, locked, archived or unpublished content', function () {
    app(ContentDraftService::class)->create($this->editor, Page::class, pageInput(['title' => 'Secret draft', 'slug' => 'draft']));
    publishContent(Page::class, pageInput(['title' => 'Secret unlisted', 'slug' => 'unlisted', 'visibility' => 'unlisted']), $this->editor);
    publishContent(Page::class, pageInput(['title' => 'Secret password', 'slug' => 'password', 'visibility' => 'password', 'password' => 'secret pass']), $this->editor);
    publishContent(Page::class, pageInput(['title' => 'Secret private', 'slug' => 'private', 'visibility' => 'private']), $this->editor);
    publishContent(Page::class, pageInput(['title' => 'Secret members', 'slug' => 'members', 'visibility' => 'members']), $this->editor);
    $locked = publishContent(Page::class, pageInput(['title' => 'Secret locked', 'slug' => 'locked']), $this->editor);
    (new ContentEditor)->syncPlans($locked, ['plan_ids' => [SubscriptionPlan::factory()->create()->id]]);
    $gone = publishContent(Post::class, postInput(['title' => 'Secret gone', 'slug' => 'gone']), $this->editor);
    app(ContentPublisher::class)->unpublish($this->editor, $gone);
    $archived = publishContent(Post::class, postInput(['title' => 'Secret archived', 'slug' => 'archived']), $this->editor);
    app(ContentPublisher::class)->archive($this->editor, $archived->fresh());

    expect(searchTitles('secret'))->toBe([])
        ->and(SearchDocument::query()->count())->toBe(0);
});

test('a scheduled change stays out of search until it is published', function () {
    $page = publishContent(Page::class, pageInput(['title' => 'Old name', 'slug' => 'about']), $this->editor);
    $draft = app(ContentDraftService::class);
    $page = $page->fresh();
    $draft->saveDraft($this->editor, $page, pageInput(['title' => 'New name', 'slug' => 'about']), $page->lock_version);
    app(ContentPublisher::class)->schedule($this->editor, $page->fresh(), now()->addDay());

    expect(searchTitles('name'))->toBe(['Old name']);
});

test('posts are left out of search when the blog is turned off', function () {
    publishContent(Page::class, pageInput(['title' => 'Garden page', 'slug' => 'garden']), $this->editor);
    publishContent(Post::class, postInput(['title' => 'Garden post', 'slug' => 'garden-post']), $this->editor);
    setSetting(Features::BLOG, 'false');

    expect(searchTitles('garden'))->toBe(['Garden page']);
});

test('results link to the right address and are paginated', function () {
    $home = publishContent(Page::class, pageInput(['title' => 'Welcome home', 'slug' => 'welcome']), $this->editor);
    setSetting(Homepage::SETTING, (string) $home->id);

    foreach (range(1, 12) as $i) {
        publishContent(Post::class, postInput(['title' => "Welcome note {$i}", 'slug' => "note-{$i}"]), $this->editor);
    }

    $this->get('/search?q=welcome')->assertInertia(fn (Assert $page) => $page
        ->component('website/search')
        ->where('results.total', 13)
        ->where('results.last_page', 2)
        ->has('results.data', 10)
        ->where('results.data.0.type', 'Post')
        ->where('results.data.0.url', route('blog.show', ['slug' => 'note-12']))
        ->where('results.next_url', fn (string $url) => str_contains($url, 'q=welcome') && str_contains($url, 'page=2')));

    $this->get('/search?q=welcome&page=2')->assertInertia(fn (Assert $page) => $page->has('results.data', 3));
    $this->get('/search?q=home')->assertInertia(fn (Assert $page) => $page
        ->where('results.data.0.type', 'Page')
        ->where('results.data.0.url', url('/')));
});

test('search text is treated literally and results pages are not indexed', function () {
    publishContent(Page::class, pageInput(['title' => '100% natural', 'slug' => 'natural']), $this->editor);
    publishContent(Page::class, pageInput(['title' => '100 things', 'slug' => 'things']), $this->editor);

    expect(searchTitles('100%'))->toBe(['100% natural'])
        ->and(searchTitles('_'))->toBe([]);

    $this->get('/search?q=natural')->assertSee('noindex, nofollow', false);
    $this->get('/search')->assertOk()->assertInertia(fn (Assert $page) => $page->where('query', '')->where('results.total', 0));
});

test('renaming a category updates search', function () {
    $category = Category::create(['name' => 'Recipes', 'slug' => 'recipes']);
    publishContent(Post::class, postInput(['title' => 'Soup', 'slug' => 'soup', 'category_ids' => [$category->id]]), $this->editor);

    $category->update(['name' => 'Cooking']);

    expect(searchTitles('cooking'))->toBe(['Soup'])
        ->and(searchTitles('recipes'))->toBe([]);
});

test('the index can be rebuilt from live content', function () {
    publishContent(Page::class, pageInput(['title' => 'About us', 'slug' => 'about']), $this->editor);
    SearchDocument::query()->delete();

    $this->artisan('cms:search-index')->expectsOutputToContain('Indexed 1')->assertSuccessful();

    expect(searchTitles('about'))->toBe(['About us'])
        ->and(app(SearchIndex::class)->rebuild())->toBe(1);
});

test('the header shows a search button by default', function () {
    $this->get('/blog')->assertInertia(fn (Assert $page) => $page->where('design.header.show_search', true));
});

test('the documentation is searched on its own', function () {
    $docs = fn (string $query) => $this->getJson('/search/docs?q='.urlencode($query))->assertOk()->json('results');
    publishContent(Page::class, pageInput(['title' => 'Installing Press', 'slug' => 'docs/install', 'template' => 'docs', 'blocks' => [['type' => 'rich_text', 'data' => ['content' => richText('Run composer first.')]]]]), $this->editor);
    publishContent(Page::class, pageInput(['title' => 'Installing a kitchen', 'slug' => 'kitchen']), $this->editor);
    publishContent(Post::class, postInput(['title' => 'Installing news', 'slug' => 'news']), $this->editor);
    publishContent(Page::class, pageInput(['title' => 'Installing in secret', 'slug' => 'docs/secret', 'template' => 'docs', 'visibility' => 'private']), $this->editor);
    app(ContentDraftService::class)->create($this->editor, Page::class, pageInput(['title' => 'Installing later', 'slug' => 'docs/later', 'template' => 'docs']));

    expect($docs('installing'))->toBe([['title' => 'Installing Press', 'url' => '/docs/install', 'snippet' => 'Run composer first.']])
        ->and($docs('composer'))->toHaveCount(1)
        ->and($docs('kitchen'))->toBe([])
        ->and($docs('i'))->toBe([])
        ->and($docs(''))->toBe([]);
    $this->getJson('/search/docs?q[]=x')->assertOk()->assertExactJson(['results' => []]);

    setSetting(Features::PUBLIC_SEARCH, 'false');
    $this->getJson('/search/docs?q=installing')->assertNotFound();
});
