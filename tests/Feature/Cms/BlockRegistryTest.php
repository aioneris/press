<?php

use App\Blocks\BlockRegistry;
use App\Blocks\BlockType;
use App\Support\SafeUrl;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    $this->registry = app(BlockRegistry::class);
});

/**
 * @return array<string, list<string>>
 */
function blockErrors(BlockRegistry $registry, array $blocks): array
{
    try {
        $registry->validate($blocks);
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

test('the core block types are registered with complete metadata', function () {
    expect(array_keys($this->registry->all()))->toBe(['hero', 'rich_text', 'image', 'section', 'gallery', 'image_text', 'feature_grid', 'call_to_action', 'faq', 'testimonials', 'video', 'spacer', 'files', 'services', 'team', 'logos', 'stats', 'portfolio', 'contact_details', 'opening_hours', 'social_links', 'announcement', 'post_list', 'author', 'table_of_contents', 'form', 'pricing_table', 'reusable_section', 'callout', 'collection_list', 'entry_fields', 'breadcrumbs', 'record_form', 'record_list', 'record_detail', 'record_numbers', 'record_chart']);

    foreach ($this->registry->all() as $type) {
        $meta = $type->toArray();
        expect($meta['name'])->not->toBeEmpty()
            ->and($meta['description'])->not->toBeEmpty()
            ->and($meta['icon'])->not->toBeEmpty()
            ->and($meta['version'])->toBeGreaterThanOrEqual(1);
    }
});

test('unknown block types are rejected when saving', function () {
    expect(blockErrors($this->registry, [['type' => 'html', 'data' => ['html' => '<script></script>']]]))
        ->toHaveKey('blocks.0.type');
});

test('unknown fields and invalid options are rejected', function () {
    $errors = blockErrors($this->registry, [
        ['type' => 'hero', 'data' => ['heading' => 'Hi', 'variant' => 'spinning', 'css' => 'color:red']],
    ]);

    expect($errors)->toHaveKeys(['blocks.0.data', 'blocks.0.data.variant']);
});

test('unsupported presentation settings are rejected', function () {
    $errors = blockErrors($this->registry, [
        ['type' => 'hero', 'data' => ['heading' => 'Hi'], 'settings' => ['background' => '#ff0000', 'style' => 'x']],
    ]);

    expect($errors)->toHaveKeys(['blocks.0.settings', 'blocks.0.settings.background']);
});

test('block order is preserved and ids are generated once', function () {
    $blocks = $this->registry->validate([
        ['type' => 'hero', 'data' => ['heading' => 'One']],
        ['id' => 'keep-me', 'type' => 'hero', 'data' => ['heading' => 'Two']],
        ['type' => 'hero', 'data' => ['heading' => 'Three']],
    ]);

    expect(array_column(array_column($blocks, 'data'), 'heading'))->toBe(['One', 'Two', 'Three'])
        ->and($blocks[1]['id'])->toBe('keep-me')
        ->and($this->registry->validate($blocks))->toBe($blocks);
});

test('duplicate block ids are rejected', function () {
    expect(blockErrors($this->registry, [
        ['id' => 'same', 'type' => 'hero', 'data' => ['heading' => 'A']],
        ['id' => 'same', 'type' => 'hero', 'data' => ['heading' => 'B']],
    ]))->toHaveKey('blocks.1.id');
});

test('sections hold blocks in a fixed number of columns', function () {
    $blocks = $this->registry->validate([[
        'type' => 'section',
        'data' => ['variant' => 'two_equal', 'columns' => [
            ['blocks' => [['type' => 'rich_text', 'data' => ['content' => richText('Left')]]]],
            ['blocks' => [['type' => 'hero', 'data' => ['heading' => 'Right']]]],
        ]],
    ]]);

    expect($blocks[0]['data']['columns'][0]['blocks'][0]['id'])->toBeString();

    expect(blockErrors($this->registry, [[
        'type' => 'section',
        'data' => ['variant' => 'three', 'columns' => [['blocks' => []]]],
    ]]))->toHaveKey('blocks.0.data.columns');
});

test('sections cannot be nested', function () {
    $errors = blockErrors($this->registry, [[
        'type' => 'section',
        'data' => ['variant' => 'single', 'columns' => [
            ['blocks' => [['type' => 'section', 'data' => ['variant' => 'single', 'columns' => [['blocks' => []]]]]]],
        ]],
    ]]);

    expect($errors)->toHaveKey('blocks.0.data.columns.0.blocks.0');
});

test('documents with too many blocks are rejected', function () {
    config()->set('cms.blocks.max_blocks', 3);
    $hero = ['type' => 'hero', 'data' => ['heading' => 'x']];

    expect(blockErrors($this->registry, [$hero, $hero, $hero, $hero]))->toHaveKey('blocks');
});

test('older block versions are migrated without losing fields', function () {
    $registry = new BlockRegistry;
    $registry->register(new class extends BlockType
    {
        public function type(): string
        {
            return 'quote';
        }

        public function name(): string
        {
            return 'Quote';
        }

        public function description(): string
        {
            return 'A quotation.';
        }

        public function schemaVersion(): int
        {
            return 2;
        }

        public function rules(): array
        {
            return ['text' => ['required', 'string'], 'attribution' => ['nullable', 'string'], 'legacy_note' => ['nullable', 'string']];
        }

        public function upgrade(int $fromVersion, array $data): array
        {
            // v1 called the field "author"; v2 calls it "attribution".
            $data['attribution'] = $data['author'] ?? null;
            unset($data['author']);

            return $data;
        }
    });

    $old = [['id' => 'q1', 'type' => 'quote', 'version' => 1, 'data' => ['text' => 'Hi', 'author' => 'Ada', 'legacy_note' => 'kept']]];

    $upgraded = $registry->validate($old);

    expect($upgraded[0]['version'])->toBe(2)
        ->and($upgraded[0]['data'])->toMatchArray(['text' => 'Hi', 'attribution' => 'Ada', 'legacy_note' => 'kept']);

    expect(blockErrors($registry, [['type' => 'quote', 'version' => 3, 'data' => ['text' => 'x']]]))
        ->toHaveKey('blocks.0.version');
});

test('invalid historical blocks render as a safe fallback instead of breaking the page', function () {
    Log::spy();

    $prepared = $this->registry->prepareForRender([
        ['id' => 'ok', 'type' => 'hero', 'version' => 1, 'data' => ['heading' => 'Fine']],
        ['id' => 'gone', 'type' => 'carousel', 'version' => 1, 'data' => []],
        ['id' => 'bad', 'type' => 'hero', 'version' => 1, 'data' => ['heading' => str_repeat('x', 500)]],
    ], ['page_id' => 1]);

    expect(array_column($prepared, 'type'))->toBe(['hero', 'unsupported', 'unsupported'])
        ->and($prepared[1])->toMatchArray(['id' => 'gone', 'data' => []]);

    Log::shouldHaveReceived('warning')->twice();
});

test('button links must use safe URLs', function (string $url) {
    expect(blockErrors($this->registry, [[
        'type' => 'hero',
        'data' => ['heading' => 'Hi', 'buttons' => [['label' => 'Go', 'url' => $url, 'style' => 'primary']]],
    ]]))->toHaveKey('blocks.0.data.buttons.0.url');
})->with([
    'javascript' => 'javascript:alert(1)',
    'mixed case javascript' => 'JaVaScRiPt:alert(1)',
    'tab smuggling' => "java\tscript:alert(1)",
    'data uri' => 'data:text/html,<script>alert(1)</script>',
    'vbscript' => 'vbscript:msgbox(1)',
    'protocol relative' => '//evil.example',
    'backslash' => '/\\evil.example',
]);

test('safe link formats are accepted', function (string $url) {
    expect(SafeUrl::isSafe($url))->toBeTrue();
})->with(['https://example.com/a?b=c', 'http://example.com', '/about', '#contact', 'mailto:hello@example.com', 'tel:+2348012345678']);

test('rich text only accepts allow-listed elements', function () {
    $doc = ['type' => 'doc', 'content' => [
        ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => '<script>alert(1)</script>']]],
        ['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Title', 'marks' => [['type' => 'bold']]]]],
        ['type' => 'bulletList', 'content' => [['type' => 'listItem', 'content' => [['type' => 'paragraph']]]]],
        ['type' => 'table', 'content' => [['type' => 'tableRow', 'content' => [['type' => 'tableCell', 'attrs' => ['colspan' => 1, 'rowspan' => 1, 'colwidth' => null], 'content' => [['type' => 'paragraph']]]]]]],
        ['type' => 'codeBlock', 'attrs' => ['language' => 'php'], 'content' => [['type' => 'text', 'text' => 'echo 1;']]],
    ]];

    // Script-looking *text* is fine: it is stored and later rendered as text, never as HTML.
    expect(blockErrors($this->registry, [['type' => 'rich_text', 'data' => ['content' => $doc]]]))->toBe([]);

    $withHtml = ['type' => 'doc', 'content' => [['type' => 'rawHtml', 'attrs' => ['html' => '<img onerror=alert(1)>']]]];
    expect(blockErrors($this->registry, [['type' => 'rich_text', 'data' => ['content' => $withHtml]]]))
        ->toHaveKey('blocks.0.data.content.content.0');

    $withStyle = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'attrs' => ['style' => 'color:red']]]];
    expect(blockErrors($this->registry, [['type' => 'rich_text', 'data' => ['content' => $withStyle]]]))
        ->toHaveKey('blocks.0.data.content.content.0.attrs.style');
});

test('rich text links must use safe URLs', function () {
    $doc = ['type' => 'doc', 'content' => [['type' => 'paragraph', 'content' => [[
        'type' => 'text', 'text' => 'click', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(1)']]],
    ]]]]];

    expect(blockErrors($this->registry, [['type' => 'rich_text', 'data' => ['content' => $doc]]]))
        ->toHaveKey('blocks.0.data.content.content.0.content.0.marks.0.attrs.href');
});

test('rich text images must come from the media library', function () {
    $doc = ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['src' => 'https://evil.example/x.png']]]];

    $errors = blockErrors($this->registry, [['type' => 'rich_text', 'data' => ['content' => $doc]]]);

    expect($errors)->toHaveKeys(['blocks.0.data.content.content.0.attrs.src', 'blocks.0.data.content.content.0.attrs.media_id']);
});

test('media references are collected from every block, including nested ones', function () {
    $blocks = $this->registry->validate([
        ['type' => 'image', 'data' => ['media_id' => 5]],
        ['type' => 'section', 'data' => ['variant' => 'single', 'columns' => [['blocks' => [
            ['type' => 'rich_text', 'data' => ['content' => ['type' => 'doc', 'content' => [['type' => 'image', 'attrs' => ['media_id' => 7]]]]]],
        ]]]]],
    ]);

    expect($this->registry->mediaReferences($blocks))->toBe([
        'blocks.0.data.media_id' => 5,
        'blocks.1.data.columns.0.blocks.0.data.content.content.0.attrs.media_id' => 7,
    ]);
});
