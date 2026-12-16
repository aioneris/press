<?php

use App\Blocks\BlockRegistry;
use App\Services\Design\Contrast;
use App\Services\Design\ThemePresets;
use Chikaima\PressAi\Pictures\Pictures;
use Chikaima\PressAi\SiteBuilder\BlockCatalogue;
use Chikaima\PressAi\SiteBuilder\BrandTheme;
use Chikaima\PressAi\SiteBuilder\MarkdownToRichText;
use Chikaima\PressAi\SiteBuilder\PageWriter;
use Chikaima\PressAi\SiteBuilder\SiteGenerator;
use Chikaima\PressAi\SiteBuilder\SitePlanner;
use Chikaima\PressAi\SiteBuilder\Usage;
use Chikaima\PressAi\Tests\Support\BakerySite;
use Chikaima\PressAi\Tests\Support\ScriptedLanguageModel;
use Tests\TestCase;

require_once __DIR__.'/Support/ScriptedLanguageModel.php';
require_once __DIR__.'/Support/BakerySite.php';

pest()->extend(TestCase::class);

test('markdown becomes rich text the core accepts', function () {
    $document = app(MarkdownToRichText::class)->convert("# Title\n\nSome **bold** and *italic* text with a [link](/about).\nSame paragraph.\n\n- One\n- Two\n\n3. Third\n\n> A quote\n\n---\n\n<script>alert(1)</script>");

    expect($document['content'][0])->toBe(['type' => 'heading', 'attrs' => ['level' => 2], 'content' => [['type' => 'text', 'text' => 'Title']]])
        ->and($document['content'][1]['content'])->toBe([
            ['type' => 'text', 'text' => 'Some '],
            ['type' => 'text', 'text' => 'bold', 'marks' => [['type' => 'bold']]],
            ['type' => 'text', 'text' => ' and '],
            ['type' => 'text', 'text' => 'italic', 'marks' => [['type' => 'italic']]],
            ['type' => 'text', 'text' => ' text with a '],
            ['type' => 'text', 'text' => 'link', 'marks' => [['type' => 'link', 'attrs' => ['href' => '/about']]]],
            ['type' => 'text', 'text' => '. Same paragraph.'],
        ])
        ->and(array_column($document['content'], 'type'))->toBe(['heading', 'paragraph', 'bulletList', 'orderedList', 'blockquote', 'horizontalRule'])
        ->and($document['content'][3]['attrs'])->toBe(['start' => 3])
        ->and(json_encode($document))->not->toContain('script');

    expect(fn () => app(BlockRegistry::class)->validate([['type' => 'rich_text', 'data' => ['content' => $document]]]))->not->toThrow(Exception::class);
});

test('the catalogue only offers blocks the builder can fill in', function () {
    $catalogue = app(BlockCatalogue::class);

    expect($catalogue->types())->toBe(BlockCatalogue::TYPES)
        ->and($catalogue->types())->not->toContain('post_list', 'pricing_table', 'reusable_section', 'video', 'files')
        ->and($catalogue->describe())->toContain('### hero (Hero)', 'heading: required|string|max:160', '{"markdown": "..."}')
        ->and($catalogue->describe())->not->toContain('### pricing_table');
});

test('the plan is tidied before anything relies on it', function () {
    $plan = app(SitePlanner::class)->tidy([
        'summary' => 'A bakery.',
        'preset' => 'neon',
        'header_layout' => 'sideways',
        'header_button' => ['label' => 'Go', 'page_key' => 'missing'],
        'contact_form' => true,
        'images' => [
            ['key' => 'Loaf Picture!', 'alt' => '', 'color_from' => 'brown', 'color_to' => '#ABCDEF', 'shape' => 'stars'],
            ['key' => 'loaf-picture', 'alt' => 'Second', 'color_from' => '#000000', 'color_to' => '#ffffff', 'shape' => 'circles'],
        ],
        'pages' => [
            ['key' => 'start', 'title' => 'Welcome', 'slug' => 'welcome', 'outline' => 'Hero.', 'in_menu' => true],
            ['key' => 'About Us', 'title' => 'About', 'slug' => 'About Us!', 'outline' => '', 'in_menu' => true],
            ['key' => 'about-us', 'title' => 'More about', 'slug' => 'about-us', 'outline' => '', 'in_menu' => false],
            ['key' => 'x', 'title' => '   ', 'slug' => 'x', 'outline' => '', 'in_menu' => true],
        ],
    ]);

    expect($plan['preset'])->toBe('clean')
        ->and($plan['header_layout'])->toBe('logo_left')
        ->and($plan['header_button'])->toBeNull()
        ->and(array_column($plan['pages'], 'key'))->toBe(['home', 'about-us', 'about-us-2'])
        ->and(array_column($plan['pages'], 'slug'))->toBe(['home', 'about-us', 'about-us-2'])
        ->and($plan['pages'][0]['in_menu'])->toBeFalse()
        ->and(array_column($plan['images'], 'key'))->toBe(['loaf-picture', 'loaf-picture-2'])
        ->and($plan['images'][0])->toBe(['key' => 'loaf-picture', 'alt' => 'Abstract artwork', 'subject' => '', 'colors' => ['#1e3a8a', '#abcdef'], 'shape' => 'waves'])
        // No brand colours or valid choices: the preset as it is.
        ->and($plan['theme'])->toBe(['colors' => ThemePresets::get('clean')['colors'], 'typography' => ThemePresets::get('clean')['typography'], 'layout' => ThemePresets::get('clean')['layout']]);
});

test('the plan is capped at the most pages and pictures', function () {
    $plan = app(SitePlanner::class)->tidy([
        'pages' => array_map(fn ($n) => ['key' => "p{$n}", 'title' => "Page {$n}", 'slug' => "p{$n}", 'outline' => '', 'in_menu' => true], range(1, 12)),
        'images' => array_map(fn ($n) => ['key' => "i{$n}", 'alt' => 'x', 'color_from' => '#000000', 'color_to' => '#ffffff', 'shape' => 'waves'], range(1, 12)),
    ]);

    expect($plan['pages'])->toHaveCount(SitePlanner::MAX_PAGES)
        ->and($plan['images'])->toHaveCount(SitePlanner::MAX_IMAGES);
});

test('a page with invalid blocks is sent back with the errors and fixed', function () {
    $plan = app(SitePlanner::class)->tidy(BakerySite::plan());
    $broken = BakerySite::page([
        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => str_repeat('x', 200), 'subheading' => null, 'image_id' => null, 'buttons' => []]],
        ['type' => 'image_text', 'data' => ['media_id' => '@media:croissant', 'alt' => null, 'image_position' => 'left', 'eyebrow' => null, 'heading' => 'Pastries', 'text' => null, 'buttons' => []]],
    ]);
    $model = new ScriptedLanguageModel([$broken, BakerySite::menu()]);
    $usage = new Usage;

    $page = app(PageWriter::class)->write($model, BakerySite::DESCRIPTION, $plan, $plan['pages'][1], $usage);

    expect($model->requests)->toHaveCount(2)
        ->and($usage->requests)->toBe(2)
        ->and($page['dropped'])->toBe([])
        ->and(array_column($page['blocks'], 'type'))->toBe(['hero', 'services'])
        ->and($page['blocks'][1]['settings'])->toBe(['background' => 'muted']);

    $retry = $model->requests[1]->messages[2]['content'];
    expect($model->requests[1]->messages)->toHaveCount(3)
        ->and($retry)->toContain('block 1 (hero): data.heading')
        ->and($retry)->toContain('block 2 (image_text): data.media_id: unknown picture [croissant]. Use one of: loaf, unused.');
});

test('blocks that stay invalid are left out after the last attempt', function () {
    $plan = app(SitePlanner::class)->tidy(BakerySite::plan());
    $reply = BakerySite::page([
        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Our menu', 'subheading' => null, 'image_id' => null, 'buttons' => []]],
        ['type' => 'faq', 'data' => ['heading' => null, 'items' => []]],
    ]);
    $model = new ScriptedLanguageModel(array_fill(0, PageWriter::ATTEMPTS, $reply));

    $page = app(PageWriter::class)->write($model, BakerySite::DESCRIPTION, $plan, $plan['pages'][1], new Usage);

    expect($model->requests)->toHaveCount(PageWriter::ATTEMPTS)
        ->and(array_column($page['blocks'], 'type'))->toBe(['hero'])
        ->and($page['dropped'])->toBe(['faq']);
});

test('a page with nothing usable still gets a heading', function () {
    $plan = app(SitePlanner::class)->tidy(BakerySite::plan());
    $model = new ScriptedLanguageModel(array_fill(0, PageWriter::ATTEMPTS, ['seo_description' => '', 'blocks' => [['type' => 'hero', 'data_json' => 'not json', 'background' => 'none']]]));

    $page = app(PageWriter::class)->write($model, BakerySite::DESCRIPTION, $plan, $plan['pages'][1], new Usage);

    expect($page['blocks'])->toBe([['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Our menu', 'subheading' => null, 'image_id' => null, 'buttons' => []]]])
        ->and($page['seo_description'])->toBeNull();
});

test('the instructions stay the same between pages so they can be cached', function () {
    $plan = app(SitePlanner::class)->tidy(BakerySite::plan());
    $model = new ScriptedLanguageModel([BakerySite::menu(), BakerySite::contact()]);
    $writer = app(PageWriter::class);

    $writer->write($model, BakerySite::DESCRIPTION, $plan, $plan['pages'][1], new Usage);
    $writer->write($model, BakerySite::DESCRIPTION, $plan, $plan['pages'][2], new Usage);

    expect($model->requests[0]->system)->toBe($model->requests[1]->system)
        ->and($model->requests[0]->messages[0]['content'])->toContain('Write the page "Our menu"')
        ->and($model->requests[1]->messages[0]['content'])->toContain('Write the page "Order a cake"');
});

test('a whole site becomes a template definition with only what the pages use', function () {
    $model = new ScriptedLanguageModel([BakerySite::plan(), BakerySite::home(), BakerySite::menu(), BakerySite::contact()]);
    $usage = new Usage;
    $steps = [];

    $output = app(SiteGenerator::class)->generate($model, BakerySite::DESCRIPTION, $usage, function (string $step, int $percent) use (&$steps) {
        $steps[] = [$step, $percent];
    });

    $definition = $output['template']->definition();

    expect($output['template']->preset())->toBe('editorial')
        ->and($usage->requests)->toBe(4)
        ->and($usage->outputTokens)->toBe(200)
        ->and(array_keys($definition['media']))->toBe(['loaf'])
        ->and($definition['forms'])->toHaveKey('contact')
        ->and($definition['homepage'])->toBe('home')
        ->and(array_keys($definition['pages']))->toBe(['home', 'menu', 'contact'])
        ->and($definition['pages']['home']['template'])->toBe('landing')
        ->and($definition['pages']['contact']['slug'])->toBe('order')
        ->and($definition['pages']['home']['blocks'][0]['data']['image_id'])->toBe('@media:loaf')
        ->and($definition['pages']['home']['blocks'][1]['data']['content']['type'])->toBe('doc')
        ->and($definition['design']['header']['primary_cta'])->toBe(['label' => 'Order a cake', 'url' => '{page:contact}'])
        ->and(array_column($definition['design']['menus']['main']['items'], 'target'))->toBe(['@page:menu', '@page:contact'])
        ->and(array_column($definition['design']['menus']['footer']['items'], 'target'))->toBe(['@page:home', '@page:menu', '@page:contact'])
        ->and($definition['design']['theme']['typography'])->toBe(ThemePresets::get('editorial')['typography'])
        ->and($output['pictures'])->toBe([])
        ->and(array_column($steps, 0))->toBe([
            'Planning the pages and the look',
            'Writing Home (page 1 of 3)',
            'Writing Our menu (page 2 of 3)',
            'Writing Order a cake (page 3 of 3)',
            'Saving the drafts',
        ]);
});

test('the plan chooses brand colours, fonts and layout on top of the preset', function () {
    $plan = app(SitePlanner::class)->tidy(BakerySite::plan([
        'brand' => ['primary' => '#0F766E', 'accent' => '#f59e0b', 'background' => '#fffaf2'],
        'typography' => ['heading_font' => 'fraunces', 'body_font' => 'inter', 'scale' => 'dramatic', 'heading_weight' => '9000'],
        'layout' => ['radius' => 'lg', 'button' => 'pill', 'card' => 'elevated', 'shadow' => 'glow'],
    ]));

    $editorial = ThemePresets::get('editorial');

    expect($plan['preset'])->toBe('editorial')
        // Readable already, so kept as chosen.
        ->and($plan['theme']['colors']['light']['primary'])->toBe('#0f766e')
        ->and($plan['theme']['colors']['light']['background'])->toBe('#fffaf2')
        ->and($plan['theme']['typography']['heading_font'])->toBe('fraunces')
        ->and($plan['theme']['typography']['body_font'])->toBe('inter')
        ->and($plan['theme']['typography']['scale'])->toBe('dramatic')
        // Not an option: the preset's own value.
        ->and($plan['theme']['typography']['heading_weight'])->toBe($editorial['typography']['heading_weight'])
        ->and($plan['theme']['layout']['button'])->toBe('pill')
        ->and($plan['theme']['layout']['shadow'])->toBe($editorial['layout']['shadow'])
        ->and(Contrast::warnings($plan['theme']['colors']))->toBe([]);
});

test('brand colours are adjusted until text on them is readable, in both modes', function () {
    // A pale yellow primary, a dark background and a light accent: none readable as given.
    $theme = app(BrandTheme::class)->make('clean', ['primary' => '#fde68a', 'accent' => '#fef9c3', 'background' => '#1e293b']);
    $colors = $theme['colors'];

    expect(Contrast::warnings($colors))->toBe([])
        ->and($colors['light']['primary'])->not->toBe('#fde68a')
        ->and(Contrast::ratio($colors['light']['primary'], $colors['light']['background']))->toBeGreaterThanOrEqual(4.5)
        // Backgrounds stay light enough for dark text.
        ->and(Contrast::ratio('#ffffff', $colors['light']['background']))->toBeLessThanOrEqual(1.15)
        // Dark mode keeps the preset's dark neutrals.
        ->and($colors['dark']['background'])->toBe(ThemePresets::get('clean')['colors']['dark']['background'])
        ->and(Contrast::ratio($colors['dark']['primary'], $colors['dark']['background']))->toBeGreaterThanOrEqual(4.5);
});

test('every preset stays readable with any brand colour', function (string $preset, string $primary) {
    $theme = app(BrandTheme::class)->make($preset, ['primary' => $primary, 'accent' => $primary, 'background' => '#ffffff']);

    expect(Contrast::warnings($theme['colors']))->toBe([]);
})->with(array_keys(ThemePresets::names()))->with(['#ffffff', '#000000', '#ff0000', '#00ff00', '#7c3aed', '#facc15', '#0ea5e9', '#808080']);

test('the planner asks for photo subjects when pictures are photos', function () {
    $planner = app(SitePlanner::class);

    expect($planner->instructions(Pictures::STOCK))->toContain('real photographs', 'subject: what the photo shows')
        ->and($planner->instructions(Pictures::DRAWN))->toContain('abstract gradient artworks')
        ->and($planner->instructions())->toContain('brand: three #rrggbb colours', 'heading_font and body_font from: instrument_sans')
        ->and($planner->schema()['required'])->toContain('brand', 'typography', 'layout')
        ->and($planner->schema()['properties']['layout']['properties']['button']['enum'])->toBe(['rounded', 'pill', 'square']);
});
