<?php

use App\Filament\Resources\PageResource\Pages\CreatePage;
use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Models\Category;
use App\Models\Media;
use App\Models\Page;
use Filament\Facades\Filament;
use Illuminate\Support\Str;
use Livewire\Livewire;

/** Empty form fields come back as null; that is not a change. */
function withoutNulls(array $data): array
{
    $clean = [];

    foreach ($data as $key => $value) {
        if ($value !== null) {
            $clean[$key] = is_array($value) ? withoutNulls($value) : $value;
        }
    }

    return $clean;
}

beforeEach(function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->editor = cmsUser('editor');
    $this->actingAs($this->editor);
});

test('every new block survives a round trip through the page editor', function () {
    $photo = Media::factory()->create();
    $news = Category::query()->create(['name' => 'News', 'slug' => 'news']);
    $days = array_map(fn (string $day, int $i) => ['day' => $day, 'closed' => $i >= 5, 'opens' => '09:00', 'closes' => '17:30'], ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'], range(0, 6));

    $page = publishContent(Page::class, pageInput(['slug' => 'everything', 'blocks' => [
        ['type' => 'services', 'data' => ['heading' => 'Services', 'items' => [['icon' => 'rocket', 'title' => 'Websites', 'price' => 'From £900', 'link_label' => 'Book', 'link_url' => '/contact']]]],
        ['type' => 'team', 'data' => ['members' => [['name' => 'Ada', 'media_id' => $photo->id, 'links' => [['network' => 'github', 'url' => 'https://github.com/ada'], ['network' => 'x', 'url' => 'https://x.com/ada']]]]]],
        ['type' => 'logos', 'data' => ['variant' => 'grid', 'logos' => [['media_id' => $photo->id, 'name' => 'Acme']]]],
        ['type' => 'stats', 'data' => ['items' => [['value' => '98.5', 'suffix' => '%', 'label' => 'Happy clients']]]],
        ['type' => 'portfolio', 'data' => ['projects' => [['media_id' => $photo->id, 'title' => 'Rebrand', 'category' => 'Branding']]]],
        ['type' => 'contact_details', 'data' => ['source' => 'custom', 'email' => 'hi@example.com', 'address' => 'Somewhere']],
        ['type' => 'opening_hours', 'data' => ['days' => $days, 'note' => 'Closed on bank holidays']],
        ['type' => 'social_links', 'data' => ['source' => 'custom', 'links' => [['network' => 'instagram', 'url' => 'https://instagram.com/x']]]],
        ['type' => 'announcement', 'data' => ['text' => 'Spring sale', 'tone' => 'success']],
        ['type' => 'post_list', 'data' => ['source' => 'category', 'category_id' => $news->id, 'count' => 4]],
        ['type' => 'author', 'data' => ['name' => 'Ada', 'media_id' => $photo->id]],
        ['type' => 'table_of_contents', 'data' => ['depth' => 2]],
        ['type' => 'pricing_table', 'data' => ['interval' => 'annually', 'show_features' => false]],
    ]]), $this->editor);

    $before = $page->draftVersion->get('blocks');

    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->fillForm(['title' => 'Everything, again'])
        ->call('save')
        ->assertHasNoFormErrors();

    $after = $page->fresh()->draftVersion->get('blocks');

    expect($after)->toHaveCount(13)
        ->and($page->fresh()->draftVersion->get('title'))->toBe('Everything, again');

    foreach ($before as $i => $block) {
        expect($after[$i]['type'])->toBe($block['type'])
            ->and(withoutNulls($after[$i]['data']))->toEqual(withoutNulls($block['data']));
    }
});

test('an opening hours block can be added in the editor with its seven days', function () {
    Livewire::test(CreatePage::class)
        ->fillForm([
            'title' => 'Visit us',
            'slug' => 'visit-us',
            'visibility' => 'public',
            'template' => 'default',
            'blocks' => [(string) Str::uuid() => ['type' => 'opening_hours', 'data' => [
                'heading' => 'Opening hours',
                'days' => collect(['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'])
                    ->mapWithKeys(fn (string $day) => [(string) Str::uuid() => ['day' => $day, 'closed' => $day === 'sunday', 'opens' => '08:00', 'closes' => '18:00']])
                    ->all(),
                'settings' => [],
            ]]],
        ])
        ->call('create')
        ->assertHasNoFormErrors();

    $days = Page::query()->sole()->draftVersion->get('blocks.0.data.days');

    expect($days)->toHaveCount(7)
        ->and(array_keys($days))->toBe(range(0, 6))
        ->and($days[6])->toMatchArray(['day' => 'sunday', 'closed' => true]);
});

test('a documentation page with callouts and code survives the page editor', function () {
    $code = ['type' => 'doc', 'content' => [['type' => 'codeBlock', 'attrs' => ['language' => 'bash'], 'content' => [['type' => 'text', 'text' => 'php artisan migrate']]]]];
    $page = publishContent(Page::class, pageInput(['title' => 'Installation', 'slug' => 'docs/getting-started/installation', 'template' => 'docs', 'blocks' => [
        ['type' => 'rich_text', 'data' => ['content' => $code]],
        ['type' => 'callout', 'data' => ['variant' => 'warning', 'title' => 'Before you start', 'content' => richText('Run the scheduler.')]],
    ]]), $this->editor);

    Livewire::test(EditPage::class, ['record' => $page->getKey()])
        ->assertFormSet(['slug' => 'docs/getting-started/installation', 'template' => 'docs'])
        ->fillForm(['title' => 'Installing Press'])
        ->call('save')
        ->assertHasNoFormErrors();

    $draft = $page->fresh()->draftVersion;
    $callout = $draft->get('blocks')[1];

    expect($draft->get('slug'))->toBe('docs/getting-started/installation')
        ->and($callout['type'])->toBe('callout')
        ->and($callout['data']['variant'])->toBe('warning')
        ->and($callout['data']['title'])->toBe('Before you start')
        ->and($callout['data']['content']['content'][0]['content'][0]['text'])->toBe('Run the scheduler.')
        ->and($draft->get('blocks')[0]['data']['content']['content'][0]['attrs']['language'])->toBe('bash');
});
