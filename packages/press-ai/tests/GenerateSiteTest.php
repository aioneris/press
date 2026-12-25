<?php

use Aioneris\PressAi\Jobs\GenerateSite;
use Aioneris\PressAi\LanguageModels\LanguageModelException;
use Aioneris\PressAi\Models\Generation;
use Aioneris\PressAi\PressAiServiceProvider;
use Aioneris\PressAi\Tests\Support\BakerySite;
use Aioneris\PressAi\Tests\Support\ScriptedLanguageModel;
use App\Models\Form;
use App\Models\Media;
use App\Models\Page;
use App\Services\Content\ContentDraftService;
use App\Services\Design\SiteDesignService;
use App\Services\Website\Homepage;
use App\Templates\StarterHomepage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

require_once __DIR__.'/Support/ScriptedLanguageModel.php';
require_once __DIR__.'/Support/BakerySite.php';

pest()->extend(TestCase::class)->use(RefreshDatabase::class);

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    $this->admin = cmsUser('admin');
});

function bakeryGeneration(array $attributes = []): Generation
{
    return Generation::create([
        'user_id' => test()->admin->getKey(),
        'description' => BakerySite::DESCRIPTION,
        'publish' => false,
        'status' => Generation::QUEUED,
        ...$attributes,
    ]);
}

test('a site is built as drafts without touching the live website', function () {
    ScriptedLanguageModel::install([BakerySite::plan(), BakerySite::home(), BakerySite::menu(), BakerySite::contact()]);
    $design = app(SiteDesignService::class);
    $liveDesign = $design->state()->published_version_id;
    $generation = bakeryGeneration();

    GenerateSite::dispatchSync($generation);

    $generation->refresh();
    expect($generation->status)->toBe(Generation::COMPLETED)
        ->and($generation->progress)->toBe(100)
        ->and($generation->error)->toBeNull()
        ->and($generation->requests)->toBe(4)
        ->and($generation->input_tokens)->toBe(400)
        ->and($generation->cached_input_tokens)->toBe(1600)
        ->and($generation->output_tokens)->toBe(200)
        ->and($generation->model)->toBe('scripted-model')
        ->and(array_column($generation->result['pages'], 'slug'))->toBe(['home', 'menu', 'order'])
        ->and($generation->result['homepage'])->toBeNull();

    $pages = Page::query()->whereIn('id', array_column($generation->result['pages'], 'id'))->get();
    expect($pages)->toHaveCount(3)
        ->and($pages->every(fn (Page $page) => ! $page->isLive()))->toBeTrue();

    $home = $pages->firstWhere('draft_slug', 'home');
    $blocks = $home->draftVersion->content['blocks'];
    expect($blocks[0]['data']['image_id'])->toBe(Media::query()->sole()->getKey())
        ->and($blocks[0]['data']['buttons'][0]['url'])->toBe('/order')
        ->and($blocks[1]['type'])->toBe('rich_text')
        ->and($blocks[2]['settings']['background'])->toBe('primary');

    $contact = $pages->firstWhere('draft_slug', 'order');
    expect($contact->draftVersion->content['blocks'][1]['data']['form_id'])->toBe(Form::query()->sole()->getKey());

    // The design is a draft: the live design and the homepage are unchanged.
    expect($design->state()->published_version_id)->toBe($liveDesign)
        ->and($design->draft()['theme']['preset'])->toBe('editorial')
        ->and($design->draft()['header']['primary_cta'])->toBe(['label' => 'Order a cake', 'url' => '/order'])
        ->and(app(Homepage::class)->configuredId())->toBeNull();
});

test('a site can be published straight away', function () {
    ScriptedLanguageModel::install([BakerySite::plan(), BakerySite::home(), BakerySite::menu(), BakerySite::contact()]);
    $generation = bakeryGeneration(['publish' => true]);

    GenerateSite::dispatchSync($generation);

    $generation->refresh();
    $home = Page::query()->findOrFail($generation->result['homepage']);

    expect($generation->status)->toBe(Generation::COMPLETED)
        ->and($home->isLive())->toBeTrue()
        ->and($home->published_slug)->toBe('home')
        ->and(app(Homepage::class)->configuredId())->toBe($home->getKey())
        ->and(app(SiteDesignService::class)->published()['theme']['preset'])->toBe('editorial');
});

test('a published site replaces the untouched starter homepage', function () {
    ScriptedLanguageModel::install([BakerySite::plan(), BakerySite::home(), BakerySite::menu(), BakerySite::contact()]);
    $starter = app(StarterHomepage::class)->installIfNew($this->admin);
    $generation = bakeryGeneration(['publish' => true]);

    GenerateSite::dispatchSync($generation);

    $home = Page::query()->findOrFail($generation->refresh()->result['homepage']);
    expect(Page::query()->withTrashed()->find($starter))->toBeNull()
        ->and($home->published_slug)->toBe('home')
        ->and(app(Homepage::class)->configuredId())->toBe($home->getKey());
});

test('drafts and failed builds leave the starter homepage in place', function (array $answers, bool $publish) {
    ScriptedLanguageModel::install($answers);
    $starter = app(StarterHomepage::class)->installIfNew($this->admin);

    GenerateSite::dispatchSync(bakeryGeneration(['publish' => $publish]));

    expect(Page::query()->find($starter))->not->toBeNull()
        ->and(app(Homepage::class)->configuredId())->toBe($starter);
})->with([
    'drafts' => fn () => [[BakerySite::plan(), BakerySite::home(), BakerySite::menu(), BakerySite::contact()], false],
    'provider failure' => fn () => [[BakerySite::plan(), LanguageModelException::refused('anthropic', 'cyber')], true],
]);

test('taken addresses get a free one instead of replacing existing pages', function () {
    ScriptedLanguageModel::install([BakerySite::plan(), BakerySite::home(), BakerySite::menu(), BakerySite::contact()]);
    app(ContentDraftService::class)->create($this->admin, Page::class, ['title' => 'Old menu', 'slug' => 'menu']);
    $generation = bakeryGeneration();

    GenerateSite::dispatchSync($generation);

    expect(array_column($generation->refresh()->result['pages'], 'slug'))->toBe(['home', 'menu-2', 'order'])
        ->and(Page::query()->where('draft_slug', 'menu')->value('draft_title'))->toBe('Old menu');
});

test('a provider failure is reported, nothing is saved and the usage is kept', function () {
    ScriptedLanguageModel::install([BakerySite::plan(), LanguageModelException::refused('scripted', 'cyber')]);
    $generation = bakeryGeneration();

    GenerateSite::dispatchSync($generation);

    $generation->refresh();
    expect($generation->status)->toBe(Generation::FAILED)
        ->and($generation->error)->toBe('The scripted model declined the request (cyber).')
        ->and($generation->requests)->toBe(1)
        ->and(Page::query()->count())->toBe(0)
        ->and(Media::query()->count())->toBe(0);
});

test('a generation is never built twice', function () {
    $model = ScriptedLanguageModel::install([]);
    $generation = bakeryGeneration(['status' => Generation::RUNNING]);

    GenerateSite::dispatchSync($generation);

    expect($model->requests)->toBe([])
        ->and($generation->refresh()->status)->toBe(Generation::RUNNING);
});

test('a job that dies is marked as failed', function () {
    $generation = bakeryGeneration(['status' => Generation::RUNNING]);

    (new GenerateSite($generation))->failed(new RuntimeException('Timed out'));

    expect($generation->refresh()->status)->toBe(Generation::FAILED)
        ->and($generation->error)->toContain('took too long');
});

test('sites are built on their own queue connection with a long retry window', function () {
    $job = new GenerateSite(bakeryGeneration());

    expect($job->connection)->toBe(PressAiServiceProvider::QUEUE_CONNECTION)
        ->and($job->queue)->toBe('press-ai')
        ->and($job->tries)->toBe(1)
        ->and($job->timeout)->toBe(1800)
        ->and(config('queue.connections.press-ai.retry_after'))->toBeGreaterThan($job->timeout);
});

test('the design uses the brand colours, fonts and layout', function () {
    ScriptedLanguageModel::install([
        BakerySite::plan([
            'brand' => ['primary' => '#9a3412', 'accent' => '#fbbf24', 'background' => '#fffaf2'],
            'typography' => ['heading_font' => 'fraunces', 'body_font' => 'inter', 'scale' => 'default', 'heading_weight' => '700'],
            'layout' => ['container' => 'default', 'section_spacing' => 'lg', 'density' => 'comfortable', 'radius' => 'lg', 'button' => 'pill', 'card' => 'elevated', 'shadow' => 'soft'],
        ]),
        BakerySite::home(), BakerySite::menu(), BakerySite::contact(),
    ]);

    GenerateSite::dispatchSync(bakeryGeneration());

    $theme = app(SiteDesignService::class)->draft()['theme'];
    expect($theme['preset'])->toBe('editorial')
        ->and($theme['colors']['light']['primary'])->toBe('#9a3412')
        ->and($theme['colors']['light']['background'])->toBe('#fffaf2')
        ->and($theme['typography']['body_font'])->toBe('inter')
        ->and($theme['layout']['button'])->toBe('pill');
});

test('stock photos fill the pictures, crediting the photographer', function () {
    config()->set('press-ai.pictures.pexels.api_key', 'pexels-key');
    Http::fake([
        'api.pexels.com/*' => Http::response(['photos' => [['id' => 7, 'photographer' => 'Ada Baker', 'src' => ['original' => 'https://images.pexels.com/photos/7/loaf.jpeg']]]]),
        'images.pexels.com/*' => Http::response(BakerySite::jpeg(), 200, ['Content-Type' => 'image/jpeg']),
    ]);
    ScriptedLanguageModel::install([BakerySite::plan(), BakerySite::home(), BakerySite::menu(), BakerySite::contact()]);
    $generation = bakeryGeneration(['pictures' => 'stock']);

    GenerateSite::dispatchSync($generation);

    $generation->refresh();
    $media = Media::query()->sole();
    expect($generation->status)->toBe(Generation::COMPLETED)
        ->and($generation->stock_photos)->toBe(1)
        ->and($generation->pictures_generated)->toBe(0)
        ->and($media->mime_type)->toBe('image/jpeg')
        ->and($media->alt_text)->toBe('Sourdough loaves on the bakery counter')
        ->and($media->caption)->toBe('Photo by Ada Baker on Pexels');

    Http::assertSent(fn (Request $request) => str_contains($request->url(), 'api.pexels.com')
        && $request->header('Authorization')[0] === 'pexels-key'
        && $request['query'] === 'sourdough loaves on a wooden bakery counter');
});

test('generated pictures are made from the subject and counted', function () {
    config()->set('press-ai.pictures.openai.api_key', 'openai-key');
    Http::fake(['api.openai.com/*' => Http::response(['data' => [['b64_json' => base64_encode(BakerySite::jpeg())]]])]);
    ScriptedLanguageModel::install([BakerySite::plan(), BakerySite::home(), BakerySite::menu(), BakerySite::contact()]);
    $generation = bakeryGeneration(['pictures' => 'generated']);

    GenerateSite::dispatchSync($generation);

    $generation->refresh();
    expect($generation->status)->toBe(Generation::COMPLETED)
        ->and($generation->pictures_generated)->toBe(1)
        ->and($generation->picture_model)->toBe('gpt-image-1')
        ->and(Media::query()->sole()->mime_type)->toBe('image/jpeg');

    // Only the picture the pages use is made.
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => $request->hasHeader('Authorization', 'Bearer openai-key')
        && $request['model'] === 'gpt-image-1'
        && str_contains($request['prompt'], 'sourdough loaves on a wooden bakery counter'));
});

test('a picture or form given as a made-up number is asked for again, not saved', function () {
    $home = BakerySite::page([
        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Baked in Leeds', 'subheading' => null, 'image_id' => 987654, 'buttons' => []]],
        ['type' => 'form', 'data' => ['form_id' => 1, 'heading' => 'Order', 'intro' => null]],
    ]);
    $model = ScriptedLanguageModel::install([BakerySite::plan(), $home, BakerySite::home(), BakerySite::menu(), BakerySite::contact()]);

    $generation = bakeryGeneration(['publish' => true]);
    GenerateSite::dispatchSync($generation);

    expect($generation->fresh()->error)->toBeNull()
        ->and($generation->fresh()->status)->toBe(Generation::COMPLETED)
        ->and($model->requests[2]->messages[2]['content'])
        ->toContain('data.image_id: use "@media:KEY"', 'Use one of: loaf, unused.', 'data.form_id: use "@form:contact"');
});

test('a build is saved without a picture the model keeps making up', function () {
    $home = BakerySite::page([
        ['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Baked in Leeds', 'subheading' => null, 'image_id' => '987654', 'buttons' => []]],
        ['type' => 'image', 'data' => ['media_id' => '@form:contact', 'alt' => null, 'caption' => null]],
    ]);
    ScriptedLanguageModel::install([BakerySite::plan(), $home, $home, $home, BakerySite::menu(), BakerySite::contact()]);

    $generation = bakeryGeneration(['publish' => true]);
    GenerateSite::dispatchSync($generation);

    $blocks = Page::query()->where('draft_slug', 'home')->sole()->draftVersion->content['blocks'];
    expect($generation->fresh()->status)->toBe(Generation::COMPLETED)
        ->and(array_column($blocks, 'type'))->toBe(['hero'])
        ->and($blocks[0]['data']['heading'])->toBe('Baked in Leeds')
        ->and($blocks[0]['data']['image_id'])->toBeNull();
});

test('pictures are drawn when a source has no key or no picture can be had', function (bool $withKey) {
    if ($withKey) {
        config()->set('press-ai.pictures.openai.api_key', 'openai-key');
    }
    Http::fake(['api.openai.com/*' => Http::response(['error' => ['message' => 'Rejected']], 400)]);
    ScriptedLanguageModel::install([BakerySite::plan(), BakerySite::home(), BakerySite::menu(), BakerySite::contact()]);
    $generation = bakeryGeneration(['pictures' => 'generated']);

    GenerateSite::dispatchSync($generation);

    $generation->refresh();
    expect($generation->status)->toBe(Generation::COMPLETED)
        ->and($generation->pictures_generated)->toBe(0)
        ->and(Media::query()->sole()->caption)->toBeNull();
})->with(['no key' => [false], 'the image model fails' => [true]]);
