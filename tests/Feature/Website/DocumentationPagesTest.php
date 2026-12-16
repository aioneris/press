<?php

use App\Blocks\BlockRegistry;
use App\Blocks\RichText\RichTextRenderer;
use App\Models\Page;
use App\Models\Post;
use App\Services\Content\ContentDraftService;
use App\Services\Design\SiteDesignService;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;

// Documentation sites: nested page addresses, the Documentation layout,
// callouts and highlighted code.

function calloutErrors(BlockRegistry $registry, array $blocks): array
{
    try {
        $registry->validate($blocks);
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

function docsHeading(string $text, int $level = 2): array
{
    return ['type' => 'heading', 'attrs' => ['level' => $level], 'content' => [['type' => 'text', 'text' => $text]]];
}

test('a page can sit in a section of the site', function () {
    $page = publishContent(Page::class, pageInput(['title' => 'Installation', 'slug' => 'docs/getting-started/installation']));

    expect($page->published_slug)->toBe('docs/getting-started/installation');

    $this->get('/docs/getting-started/installation')->assertOk()->assertSee('Installation');
    $this->get('/docs/getting-started')->assertNotFound();
});

test('nested addresses are for pages only, and never under an application route', function (string $class, string $slug) {
    $input = $class === Post::class ? postInput(['slug' => $slug]) : pageInput(['slug' => $slug]);

    expect(fn () => app(ContentDraftService::class)->create(cmsUser('editor'), $class, $input))
        ->toThrow(ValidationException::class);
})->with([
    'a post' => [Post::class, 'guides/first-post'],
    'under the admin panel' => [Page::class, 'admin/guide'],
    'under the blog' => [Page::class, 'blog/guide'],
    'an empty section' => [Page::class, 'docs//guide'],
    'a trailing slash' => [Page::class, 'docs/'],
]);

test('the documentation layout gets the page headings and the sidebar menu', function () {
    publishContent(Page::class, pageInput([
        'title' => 'Installation',
        'slug' => 'docs/installation',
        'template' => 'docs',
        'blocks' => [
            ['type' => 'rich_text', 'data' => ['content' => ['type' => 'doc', 'content' => [docsHeading('Requirements'), docsHeading('With Docker', 3), docsHeading('Details', 4)]]]],
            ['type' => 'callout', 'data' => ['variant' => 'tip', 'content' => ['type' => 'doc', 'content' => [docsHeading('Not listed')]]]],
        ],
    ]));

    $admin = cmsUser('admin');
    $design = app(SiteDesignService::class);
    $draft = $design->draft();
    $draft['menus'][] = ['id' => 'docs-menu', 'name' => 'Documentation sidebar', 'items' => [
        ['type' => 'url', 'label' => 'Getting started', 'url' => '/docs/installation', 'new_tab' => false, 'children' => [
            ['type' => 'url', 'label' => 'Installation', 'url' => '/docs/installation', 'new_tab' => false],
        ]],
    ]];
    $draft['docs']['menu'] = 'docs-menu';
    $design->saveDraft($admin, $draft, $design->state()->lock_version);
    $design->publish($admin, $design->state()->lock_version);

    $this->get('/docs/installation')->assertOk()->assertInertia(fn (Assert $page) => $page
        ->component('website/page')
        ->where('page.template', 'docs')
        // Main headings and subheadings, but not those inside callouts.
        ->where('page.toc', [
            ['id' => 'requirements', 'text' => 'Requirements', 'level' => 2],
            ['id' => 'with-docker', 'text' => 'With Docker', 'level' => 3],
        ])
        ->where('design.docs.menu.0.label', 'Getting started')
        ->where('design.docs.menu.0.children.0.url', '/docs/installation'));
});

test('the documentation sidebar must be one of the menus', function () {
    $design = app(SiteDesignService::class);
    $draft = $design->draft();
    $draft['docs']['menu'] = 'no-such-menu';

    expect(fn () => $design->saveDraft(cmsUser('admin'), $draft, $design->state()->lock_version))
        ->toThrow(ValidationException::class);
});

test('a callout is a note, tip, warning or danger box of formatted text', function () {
    $registry = app(BlockRegistry::class);
    $content = richText('Run the scheduler.');

    expect(calloutErrors($registry, [['type' => 'callout', 'data' => ['variant' => 'warning', 'title' => 'Before you start', 'content' => $content]]]))->toBe([])
        ->and(calloutErrors($registry, [['type' => 'callout', 'data' => ['variant' => 'shout', 'content' => $content]]]))->not->toBe([])
        ->and(calloutErrors($registry, [['type' => 'callout', 'data' => ['variant' => 'note', 'content' => ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'x', 'marks' => [['type' => 'script']]]]]]]]]]))->not->toBe([]);

    publishContent(Page::class, pageInput(['slug' => 'callouts', 'blocks' => [
        ['type' => 'callout', 'data' => ['variant' => 'warning', 'title' => 'Before you start', 'content' => $content]],
    ]]));

    $this->get('/callouts')->assertInertia(fn (Assert $page) => $page
        ->where('page.blocks.0.type', 'callout')
        ->where('page.blocks.0.data.variant', 'warning')
        ->where('page.blocks.0.data.title', 'Before you start')
        ->where('page.blocks.0.data.html', '<p>Run the scheduler.</p>'));
});

test('code blocks are highlighted on the server, and stay escaped', function () {
    $code = fn (string $language, string $text) => ['type' => 'codeBlock', 'attrs' => ['language' => $language], 'content' => [['type' => 'text', 'text' => $text]]];

    $html = app(RichTextRenderer::class)->render(['type' => 'doc', 'content' => [
        $code('php', '<?php echo "<b>hi</b>"; // done'),
        $code('sh', 'cd press'),
        $code('text', '<script>'),
        $code('klingon', '<script>'),
    ]])['html'];

    expect($html)
        ->toContain('<code class="hljs language-php"><span class="hljs-meta">&lt;?php</span>')
        ->toContain('<span class="hljs-string">"&lt;b&gt;hi&lt;/b&gt;"</span>')
        ->toContain('<span class="hljs-comment">// done</span>')
        ->toContain('<code class="hljs language-sh"><span class="hljs-built_in">cd</span>')
        ->toContain('<code class="language-text">&lt;script&gt;</code>')
        ->toContain('<code class="language-klingon">&lt;script&gt;</code>')
        ->not->toContain('<script>')
        ->not->toContain('<b>');
});
