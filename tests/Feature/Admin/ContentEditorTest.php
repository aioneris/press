<?php

use App\Filament\Resources\PageResource;
use App\Filament\Resources\PageResource\Pages\CreatePage;
use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Filament\Resources\PageResource\Pages\ListPages;
use App\Filament\Resources\PageResource\Pages\PageRevisions;
use App\Filament\Resources\PostResource\Pages\CreatePost;
use App\Filament\Resources\PostResource\Pages\EditPost;
use App\Models\Category;
use App\Models\Page;
use App\Models\Post;
use App\Services\Content\ContentDraftService;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->editor = cmsUser('editor');
    $this->actingAs($this->editor);
});

function builderBlock(string $type, array $data): array
{
    return [(string) Str::uuid() => ['type' => $type, 'data' => $data + ['settings' => []]]];
}

test('editors can open the page list and the create screen', function () {
    $this->get(PageResource::getUrl('index'))->assertOk();
    $this->get(PageResource::getUrl('create'))->assertOk();
});

test('authors cannot manage pages', function () {
    $this->actingAs(cmsUser('author'));

    $this->get(PageResource::getUrl('index'))->assertForbidden();
});

test('creating a page stores a validated draft through the content services', function () {
    Livewire::test(CreatePage::class)
        ->fillForm([
            'title' => 'About us',
            'slug' => 'about-us',
            'visibility' => 'public',
            'template' => 'default',
            'show_header' => true,
            'show_footer' => true,
            'blocks' => [
                ...builderBlock('hero', ['variant' => 'centered', 'heading' => 'Hello there', 'subheading' => null, 'image_id' => null, 'buttons' => [['label' => 'Contact', 'url' => '/contact', 'style' => 'primary']]]),
                ...builderBlock('rich_text', ['content' => [
                    'type' => 'doc',
                    'content' => [['type' => 'paragraph', 'attrs' => ['textAlign' => 'start'], 'content' => [
                        ['type' => 'text', 'text' => 'Bold', 'marks' => [['type' => 'bold'], ['type' => 'superscript']]],
                        ['type' => 'text', 'text' => ' link', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com', 'target' => '_blank', 'rel' => 'noopener', 'class' => null]]]],
                    ]]],
                ]]),
            ],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $page = Page::where('draft_slug', 'about-us')->firstOrFail();
    $blocks = $page->draftVersion->get('blocks');

    expect($page->draft_title)->toBe('About us')
        ->and($page->isLive())->toBeFalse()
        ->and($blocks[0]['type'])->toBe('hero')
        ->and($blocks[0]['data']['buttons'][0]['url'])->toBe('/contact')
        // toEqual: MySQL returns JSON object keys in its own order.
        ->and($blocks[1]['data']['content']['content'][0])->toEqual(['type' => 'paragraph', 'content' => [
            ['type' => 'text', 'text' => 'Bold', 'marks' => [['type' => 'bold']]],
            ['type' => 'text', 'text' => ' link', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'https://example.com', 'target' => '_blank']]]],
        ]]);
});

test('block validation errors are shown on the block field', function () {
    Livewire::test(CreatePage::class)
        ->fillForm([
            'title' => 'Bad',
            'slug' => 'bad',
            'visibility' => 'public',
            'template' => 'default',
            'blocks' => builderBlock('call_to_action', ['variant' => 'centered', 'heading' => 'Hi', 'text' => null, 'buttons' => [['label' => 'Go', 'url' => 'javascript:alert(1)', 'style' => 'primary']]]),
        ])
        ->call('create')
        ->assertHasErrors();

    expect(Page::count())->toBe(0);
});

test('reserved slugs are rejected', function () {
    Livewire::test(CreatePage::class)
        ->fillForm(['title' => 'Admin', 'slug' => 'admin', 'visibility' => 'public', 'template' => 'default', 'blocks' => builderBlock('hero', ['variant' => 'centered', 'heading' => 'x', 'buttons' => []])])
        ->call('create')
        ->assertHasErrors(['data.slug']);
});

test('editing loads the draft and saving adds a version without touching the live page', function () {
    $page = publishContent(Page::class, pageInput(), $this->editor);

    $component = Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->assertFormSet(['title' => 'About us', 'slug' => 'about-us'])
        ->fillForm(['title' => 'About our team'])
        ->call('save')
        ->assertHasNoFormErrors();

    $page->refresh();
    expect($page->draft_title)->toBe('About our team')
        ->and($page->publishedVersion->get('title'))->toBe('About us')
        ->and($page->hasUnpublishedChanges())->toBeTrue()
        ->and($page->draftVersion->get('blocks.0.id'))->toBe($page->publishedVersion->get('blocks.0.id'));

    $component->callAction('publish')->assertNotified('Published');

    expect($page->fresh()->publishedVersion->get('title'))->toBe('About our team');
});

test('publishing an unchanged draft does not add a version', function () {
    $page = app(ContentDraftService::class)->create($this->editor, Page::class, pageInput());

    Livewire::test(EditPage::class, ['record' => $page->getKey()])->callAction('publish');

    expect($page->fresh()->isLive())->toBeTrue()
        ->and($page->versions()->count())->toBe(1);
});

test('a stale editor cannot overwrite newer changes', function () {
    $page = app(ContentDraftService::class)->create($this->editor, Page::class, pageInput());

    $component = Livewire::test(EditPage::class, ['record' => $page->getKey()]);

    app(ContentDraftService::class)->saveDraft($this->editor, $page->fresh(), pageInput(['title' => 'Someone else']), $page->fresh()->lock_version);

    $component->fillForm(['title' => 'Mine'])->call('save')->assertNotified('Someone else changed this while you were editing');

    expect($page->fresh()->draft_title)->toBe('Someone else');
});

test('the password is never sent back to the form', function () {
    $page = app(ContentDraftService::class)->create($this->editor, Page::class, pageInput(['visibility' => 'password', 'password' => 'secret pass']));

    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->assertFormSet(['visibility' => 'password', 'password' => null])
        ->call('save')
        ->assertHasNoFormErrors();

    expect($page->fresh()->draftVersion->get('password_hash'))->toBe($page->draftVersion->get('password_hash'));
});

test('an old revision can be restored as the draft', function () {
    $page = app(ContentDraftService::class)->create($this->editor, Page::class, pageInput(['title' => 'First']));
    app(ContentDraftService::class)->saveDraft($this->editor, $page->fresh(), pageInput(['title' => 'Second']), $page->fresh()->lock_version);
    $first = $page->versions()->where('version_number', 1)->first();

    $this->get(PageResource::getUrl('revisions', ['record' => $page]))->assertOk()->assertSee('First');

    Livewire::test(PageRevisions::class, ['record' => $page->getKey()])
        ->callTableAction('restore', $first)
        ->assertNotified('Version 1 restored as the draft');

    expect($page->fresh()->draft_title)->toBe('First')
        ->and($page->versions()->count())->toBe(3);
});

test('the list filters live content', function () {
    $live = publishContent(Page::class, pageInput(), $this->editor);
    $draft = app(ContentDraftService::class)->create($this->editor, Page::class, pageInput(['slug' => 'draft', 'title' => 'Draft']));

    Livewire::test(ListPages::class)
        ->assertCanSeeTableRecords([$live, $draft])
        ->filterTable('status', 'live')
        ->assertCanSeeTableRecords([$live])
        ->assertCanNotSeeTableRecords([$draft]);
});

test('posts are created with taxonomy and the featured flag', function () {
    $category = Category::create(['name' => 'News', 'slug' => 'news']);

    Livewire::test(CreatePost::class)
        ->fillForm([
            'title' => 'Launch day',
            'slug' => 'launch-day',
            'excerpt' => 'We launched.',
            'visibility' => 'public',
            'author_id' => $this->editor->id,
            'category_ids' => [(string) $category->id],
            'featured' => true,
            'blocks' => builderBlock('rich_text', ['content' => richText('Hello')]),
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $post = Post::where('draft_slug', 'launch-day')->firstOrFail();

    expect($post->draftVersion->get('category_ids'))->toBe([$category->id])
        ->and($post->draftVersion->get('featured'))->toBeTrue();

    Livewire::test(EditPost::class, ['record' => $post->getKey()])
        ->callAction('publish')
        ->assertNotified('Published');

    expect($post->fresh()->is_featured)->toBeTrue();
});

test('changing comments on a live post needs the permission to publish', function () {
    $author = cmsUser('author');
    $post = publishContent(Post::class, postInput(['author_id' => $author->id]));
    $post->forceFill(['author_id' => $author->id, 'comments_enabled' => true])->saveQuietly();
    $save = fn () => Livewire::test(EditPost::class, ['record' => $post->getRouteKey()])->set('data.comments_enabled', false)->call('save')->assertHasNoFormErrors();

    $this->actingAs($author);
    $save()->assertFormFieldIsDisabled('comments_enabled');
    expect($post->fresh()->comments_enabled)->toBeTrue();

    $this->actingAs($this->editor);
    $save();
    expect($post->fresh()->comments_enabled)->toBeFalse();
});
