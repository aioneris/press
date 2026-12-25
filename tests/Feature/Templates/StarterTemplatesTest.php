<?php

use App\Actions\Settings\UpdateSettings;
use App\Models\DesignVersion;
use App\Models\Form;
use App\Models\Media;
use App\Models\Page;
use App\Models\Post;
use App\Services\Content\ContentDraftService;
use App\Services\Content\ContentPublisher;
use App\Services\Design\SiteDesignService;
use App\Services\Design\ThemePresets;
use App\Services\Website\Homepage;
use App\Templates\StarterTemplate;
use App\Templates\StarterTemplates;
use App\Templates\TemplateInstaller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

beforeEach(function () {
    Storage::fake('public');
    Storage::fake('local');
    $this->admin = cmsUser('admin');
    $this->installer = app(TemplateInstaller::class);
});

function template(string $key): StarterTemplate
{
    return app(StarterTemplates::class)->get($key);
}

function livePage(string $slug): Page
{
    return Page::query()->where('published_slug', $slug)->sole();
}

function existingPage(string $slug, string $title = 'My own page'): Page
{
    $admin = cmsUser('admin');
    $page = app(ContentDraftService::class)->create($admin, Page::class, ['title' => $title, 'slug' => $slug, 'blocks' => [['type' => 'rich_text', 'data' => ['content' => richText('Mine')]]]]);
    app(ContentPublisher::class)->publish($admin, $page->fresh());

    return $page->fresh();
}

const TEMPLATE_KEYS = ['corporate', 'agency', 'portfolio', 'personal', 'restaurant', 'saas', 'event', 'nonprofit', 'blog', 'magazine', 'newsletter', 'knowledge', 'starter'];

test('there are twelve starter templates, and the starter homepage', function () {
    expect(array_keys(app(StarterTemplates::class)->all()))->toBe(TEMPLATE_KEYS);
});

test('a template leaves colours, fonts and layout to the theme, so it works with every one', function (string $key) {
    $template = template($key);
    $definition = $template->definition();
    // Colours only draw placeholder pictures, which take the chosen theme's.
    $words = json_encode(array_diff_key($definition, ['media' => true]));

    expect($template->customCss())->toBeNull()
        ->and($definition['design'])->not->toHaveKey('theme')
        ->and($words)->not->toMatch('/#[0-9a-f]{6}\b/i')
        ->and(ThemePresets::names())->toHaveKey($template->preset());

    foreach ($definition['media'] as $picture) {
        expect($picture['alt'])->not->toContain('tones');
    }
})->with(TEMPLATE_KEYS);

test('a template uses the name of the website', function () {
    setSetting('site.name', 'Mama Put');
    $this->installer->install($this->admin, template('restaurant'));

    $this->get('/about')->assertOk()->assertSee('The story of Mama Put')->assertDontSee('{site:name}');
});

test('each template installs a working website', function (string $key) {
    $template = template($key);
    $definition = $template->definition();

    $result = $this->installer->install($this->admin, $template);

    expect($result['pages'])->toBe(count($definition['pages']))
        ->and($result['posts'])->toBe(count($definition['posts']))
        ->and($result['skipped'])->toBe([])
        ->and($result['design'])->toBeTrue()
        ->and(Media::query()->count())->toBe(count($definition['media']))
        ->and(Form::query()->count())->toBe(count($definition['forms']));

    // Everything is live and editable content, not a fixed theme.
    expect(Page::query()->whereNull('published_version_id')->count())->toBe(0)
        ->and(Post::query()->whereNull('published_version_id')->count())->toBe(0);

    $home = livePage('home');
    expect(app(Homepage::class)->configuredId())->toBe($home->id);

    $design = app(SiteDesignService::class)->published();
    expect($design['theme']['preset'])->toBe($template->preset())
        ->and($design['menus'])->not->toBeEmpty();

    // Every menu link resolved to something real.
    foreach ($design['menus'] as $menu) {
        foreach ($menu['items'] as $item) {
            if (in_array($item['type'], ['page', 'post', 'category'], true)) {
                expect($item['target'])->toBeInt();
            }
        }
    }

    $heading = collect($definition['pages']['home']['blocks'])->firstWhere('type', 'hero')['data']['heading'];
    $this->get('/')->assertOk()->assertSee($heading);

    foreach ($definition['pages'] as $pageKey => $page) {
        if ($pageKey !== 'home') {
            $this->get('/'.$page['slug'])->assertOk()->assertSee($page['title']);
        }
    }

    foreach ($definition['posts'] as $post) {
        $this->get('/blog/'.$post['slug'])->assertOk()->assertSee($post['title']);
    }
})->with(TEMPLATE_KEYS);

test('the plan lists what already exists before anything is installed', function () {
    expect($this->installer->plan(template('corporate')))
        ->conflicts->toBe([])
        ->has_content->toBeFalse()
        ->homepage_set->toBeFalse()
        ->design_customised->toBeFalse();

    existingPage('about');

    expect($this->installer->plan(template('corporate'))['conflicts'])
        ->toBe([['type' => 'page', 'title' => 'About us', 'slug' => 'about']])
        ->and($this->installer->plan(template('corporate'))['has_content'])->toBeTrue()
        ->and(Page::query()->count())->toBe(1);
});

test('a taken address gets a new one and the existing page is untouched', function () {
    $mine = existingPage('about');
    $before = $mine->published_version_id;

    $result = $this->installer->install($this->admin, template('corporate'), ['conflicts' => TemplateInstaller::RENAME]);

    expect($result['renamed'])->toBe(['about' => 'about-2'])
        ->and($mine->fresh()->published_version_id)->toBe($before)
        ->and($mine->fresh()->draft_title)->toBe('My own page');

    $this->get('/about')->assertOk()->assertSee('My own page');
    $this->get('/about-2')->assertOk()->assertSee('Our story');

    // Links in the template follow the page to its new address.
    $menu = collect(app(SiteDesignService::class)->published()['menus'])->firstWhere('name', 'Main menu');
    expect(collect($menu['items'])->firstWhere('label', 'About')['target'])->toBe(livePage('about-2')->id);
});

test('skipping keeps the existing page and links to it instead', function () {
    $mine = existingPage('about');

    $result = $this->installer->install($this->admin, template('corporate'), ['conflicts' => TemplateInstaller::SKIP]);

    expect($result['skipped'])->toBe(['About us'])
        ->and($result['pages'])->toBe(4)
        ->and(Page::query()->where('draft_slug', 'like', 'about%')->count())->toBe(1);

    $menu = collect(app(SiteDesignService::class)->published()['menus'])->firstWhere('name', 'Main menu');
    expect(collect($menu['items'])->firstWhere('label', 'About')['target'])->toBe($mine->id);
});

test('the design and homepage are kept when the person says so', function () {
    $home = existingPage('welcome', 'Welcome');
    app(UpdateSettings::class)->handle(['site' => ['homepage_page_id' => (string) $home->id]]);
    $designs = app(SiteDesignService::class);
    $designs->saveDraft($this->admin, [...$designs->draft(), 'custom_css' => ['website' => '.x { color: red; }', 'admin' => null]], $designs->state()->lock_version);
    $designs->publish($this->admin, $designs->state()->lock_version);
    $live = $designs->published();

    expect($this->installer->plan(template('saas')))->homepage_set->toBeTrue()->design_customised->toBeTrue();

    $result = $this->installer->install($this->admin, template('saas'), ['design' => false, 'homepage' => false]);

    expect($result['design'])->toBeFalse()
        ->and($result['homepage'])->toBeNull()
        ->and(app(Homepage::class)->configuredId())->toBe($home->id)
        ->and($designs->published())->toBe($live);
});

test('a new design keeps the site owner\'s custom css and the old design stays in history', function () {
    $designs = app(SiteDesignService::class);
    $designs->saveDraft($this->admin, [...$designs->draft(), 'custom_css' => ['website' => '.mine { color: red; }', 'admin' => null]], $designs->state()->lock_version);
    $designs->publish($this->admin, $designs->state()->lock_version);
    $versions = DesignVersion::query()->count();

    $this->installer->install($this->admin, template('portfolio'));

    expect($designs->published()['custom_css']['website'])->toBe('.mine { color: red; }')
        ->and($designs->published()['theme']['preset'])->toBe('minimal')
        ->and(DesignVersion::query()->count())->toBe($versions + 1);
});

test('installing as drafts changes nothing on the live website', function () {
    $result = $this->installer->install($this->admin, template('blog'), ['publish' => false]);

    expect($result['pages'])->toBe(3)
        ->and($result['homepage'])->toBeNull()
        ->and(Page::query()->whereNotNull('published_version_id')->count())->toBe(0)
        ->and(Post::query()->whereNotNull('published_version_id')->count())->toBe(0)
        ->and(app(SiteDesignService::class)->state()->published_version_id)->toBeNull();

    $this->get('/about')->assertNotFound();
});

test('only super admins can install a template', function () {
    $this->installer->install(cmsUser('administrator'), template('corporate'));
})->throws(AuthorizationException::class);

test('a failed install leaves nothing behind', function () {
    $broken = new class extends StarterTemplate
    {
        public function key(): string
        {
            return 'broken';
        }

        public function name(): string
        {
            return 'Broken';
        }

        public function description(): string
        {
            return '';
        }

        public function icon(): string
        {
            return 'heroicon-o-x-mark';
        }

        public function preset(): string
        {
            return 'clean';
        }

        public function definition(): array
        {
            return [
                'media' => ['one' => ['file' => 'one.jpg', 'colors' => ['#000000', '#ffffff']]],
                'pages' => [
                    'ok' => ['title' => 'Fine', 'slug' => 'fine', 'blocks' => []],
                    'bad' => ['title' => 'Bad', 'slug' => 'bad', 'blocks' => [['type' => 'hero', 'data' => ['variant' => 'centered']]]],
                ],
            ];
        }
    };

    expect(fn () => $this->installer->install($this->admin, $broken))->toThrow(ValidationException::class);

    expect(Page::query()->count())->toBe(0)
        ->and(Media::query()->count())->toBe(0)
        ->and(Storage::disk('public')->allFiles())->toBe([]);
});

test('the portfolio uses its drawn illustrations, copied into demo/portfolio', function () {
    $this->installer->install($this->admin, template('portfolio'));

    $studio = Media::query()->where('filename', 'studio.jpg')->sole();

    expect(Media::query()->where('path', 'like', 'demo/portfolio/%')->count())->toBe(7)
        ->and($studio->alt_text)->toContain('Illustration')
        // Uploads are re-encoded to strip metadata, so compare the picture, not the bytes.
        ->and([$studio->width, $studio->height, $studio->mime_type])->toBe([1200, 800, 'image/jpeg'])
        ->and(Storage::disk('public')->exists($studio->path))->toBeTrue()
        // The originals stay where they are for the next install.
        ->and(is_file(resource_path('demo/portfolio/ledger.jpg')))->toBeTrue();
});

test('a template picture that is missing stops the install', function () {
    $template = new class extends StarterTemplate
    {
        public function key(): string
        {
            return 'broken';
        }

        public function name(): string
        {
            return 'Broken';
        }

        public function description(): string
        {
            return 'Missing picture';
        }

        public function icon(): string
        {
            return 'heroicon-o-photo';
        }

        public function preset(): string
        {
            return 'clean';
        }

        public function definition(): array
        {
            return ['media' => ['one' => ['file' => 'one.jpg', 'source' => 'demo/missing.jpg']], 'forms' => [], 'pages' => [], 'posts' => []];
        }
    };

    expect(fn () => $this->installer->install($this->admin, $template))->toThrow(RuntimeException::class, 'demo/missing.jpg');
    expect(Media::query()->count())->toBe(0);
});
