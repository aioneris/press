<?php

use App\Filament\Pages\SetUp;
use App\Filament\Resources\FormResource;
use App\Models\Form;
use App\Models\FormSubmission;
use App\Models\Page;
use App\Models\PreviewToken;
use App\Models\Setting;
use App\Models\User;
use App\Services\Content\ContentDraftService;
use App\Services\Content\ContentPublisher;
use App\Services\Content\PreviewTokenService;
use App\Services\Design\SiteDesignService;
use App\Services\Forms\FormFields;
use Illuminate\Support\Facades\Vite;
use Illuminate\Support\Str;
use Pest\Browser\Execution;

/*
| The main editing journeys, run in a real browser (§27.8). Run them with
| `php artisan test --testsuite=Browser`; they need Playwright's Chromium
| (`npx playwright install chromium`) and built assets (`npm run build`).
*/

beforeEach(function () {
    // Always the built assets (npm run build), even while a dev server runs.
    Vite::useHotFile(storage_path('framework/testing/no-vite-hot-file'));
    Setting::query()->updateOrCreate(['key' => SetUp::SETTING], ['value' => 'true', 'type' => 'boolean', 'group' => 'siteSettings']);
    $this->admin = cmsUser('admin');
});

test('a page is built from blocks, previewed, published, and changed without touching the live page until republished', function () {
    $this->actingAs($this->admin);

    // 1. Create a page using blocks.
    $editor = visit('/admin/pages/create')
        ->type('#form\.title', 'Spring offer')
        ->click('Add block')
        ->click('Hero')
        ->type('input[id$=".data.heading"]', 'Twenty percent off in spring')
        ->press('Create')
        ->assertSee('Edit Spring offer')
        ->assertNoJavaScriptErrors();

    $page = Page::query()->where('draft_slug', 'spring-offer')->sole();
    expect($page->published_version_id)->toBeNull();
    visit('/spring-offer')->assertDontSee('Twenty percent off in spring');

    // 2. Preview the page: the draft opens through a private link.
    $editor->pressAndWaitFor('Preview', 2);
    expect(PreviewToken::query()->count())->toBe(1);
    ['token' => $token] = app(PreviewTokenService::class)->create($this->admin, $page);
    visit(route('website.preview', ['token' => $token], absolute: false))
        ->assertSee('Twenty percent off in spring')
        ->assertNoJavaScriptErrors();

    // 3. Publish the page.
    $editor->click('.fi-header button:has-text("Publish")')->click('Confirm')->assertSee('Published');
    visit('/spring-offer')->assertSee('Twenty percent off in spring')->assertNoJavaScriptErrors();

    // 4. Edit the published page: saving changes the draft only.
    $editor->clear('input[id$=".data.heading"]')
        ->type('input[id$=".data.heading"]', 'Thirty percent off all summer')
        ->press('Save changes')
        ->assertSee('Saved');
    visit('/spring-offer')->assertSee('Twenty percent off in spring')->assertDontSee('Thirty percent off all summer');

    // 5. Publish the replacement version.
    $editor->press('Publish changes')->click('Confirm')->assertSee('Published');
    visit('/spring-offer')->assertSee('Thirty percent off all summer')->assertDontSee('Twenty percent off in spring');
});

test('a theme colour is changed and published', function () {
    $this->actingAs($this->admin);
    visit('/')->assertSourceMissing('#0f766e');

    // 6. Change and publish the website theme.
    visit('/admin/design')
        ->clear('#form\.theme\.colors\.light\.primary')
        ->type('#form\.theme\.colors\.light\.primary', '#0f766e')
        ->click('.fi-header button:has-text("Publish")')
        ->click('.fi-modal-window button:has-text("Publish")')
        ->assertSee('The website now uses this design')
        ->assertNoJavaScriptErrors();

    visit('/')->assertSourceHas('#0f766e');
});

test('a menu is created, put in the header and published', function () {
    $this->actingAs($this->admin);

    // 7. Create and publish a menu. (The site starts with a "Main menu";
    // the new one is the second, and its new link starts folded.)
    $design = visit('/admin/design')
        ->click('Menus')
        ->click('Add menu')
        ->type('input[id^="form.menus."][id$=".name"] >> nth=1', 'Top links')
        ->click('button:has-text("Add link") >> nth=1')
        ->click('.fi-fo-repeater-item-header-label:text-is("Link")')
        ->select('select[id^="form.menus."][id$=".type"] >> nth=1', 'url')
        ->type('input[id^="form.menus."][id$=".url"]', 'https://example.com/opening-times')
        ->type('input[id^="form.menus."][id$=".label"] >> nth=1', 'Opening times')
        ->click('.fi-tabs-item:has-text("Header")')
        ->select('#form\.header\.menu', 'Top links');

    $design->click('.fi-header button:has-text("Publish")')
        ->click('.fi-modal-window button:has-text("Publish")')
        ->assertSee('The website now uses this design')
        ->assertNoJavaScriptErrors();

    $published = app(SiteDesignService::class)->published();
    $menu = collect($published['menus'])->firstWhere('name', 'Top links');
    expect($published['header']['menu'])->toBe($menu['id'])
        ->and($menu['items'][0])->toMatchArray(['type' => 'url', 'url' => 'https://example.com/opening-times', 'label' => 'Opening times']);

    publishedPage($this->admin, 'visit-us', [['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Visit us']]]);
    visit('/visit-us')->assertSeeLink('Opening times');
});

test('a visitor sends a contact form', function () {
    $form = Form::query()->create([
        'name' => 'Contact us',
        'kind' => 'contact',
        'fields' => FormFields::validate(FormResource::template('contact'), 'contact'),
        'notify_emails' => ['team@example.com'],
        'submit_label' => 'Send message',
        'success_message' => 'Thanks, we will reply soon.',
    ]);
    publishedPage($this->admin, 'contact', [['type' => 'form', 'data' => ['form_id' => $form->id, 'heading' => 'Write to us']]]);
    [$name, $email, $message] = array_column($form->fields, 'key');

    // 8. Submit a public contact form.
    $page = visit('/contact')
        ->assertSee('Write to us')
        ->type("#form-{$form->id}-{$name}", 'Grace Hopper')
        ->type("#form-{$form->id}-{$email}", 'grace@example.com')
        ->type("#form-{$form->id}-{$message}", 'Could you build us a website?');

    // People take a moment to fill in a form; faster is treated as spam.
    Execution::instance()->wait(2.2);

    $page->press('Send message')
        ->assertSee('Thanks, we will reply soon.')
        ->assertNoJavaScriptErrors();

    $submission = FormSubmission::query()->sole();
    expect($submission->data[$email])->toBe('grace@example.com')
        ->and($submission->data[$message])->toBe('Could you build us a website?');
});

test('an earlier version is restored as the draft, and goes live when published', function () {
    $page = publishedPage($this->admin, 'about', [['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'First words']]]);
    $drafts = app(ContentDraftService::class);
    $input = $drafts->inputFromSnapshot($page->draftVersion->content);
    $input['blocks'][0]['data']['heading'] = 'Second words';
    $drafts->saveDraft($this->admin, $page, $input, $page->lock_version);
    app(ContentPublisher::class)->publish($this->admin, $page->fresh());
    $first = $page->versions()->orderBy('version_number')->first();
    $this->actingAs($this->admin);

    // 9. Restore a previous content version.
    visit("/admin/pages/{$page->id}/history")
        ->click("tr:has-text(\"#{$first->version_number}\") button:has-text(\"Restore\")")
        ->click('.fi-modal-window button:has-text("Confirm")')
        ->assertSee("Version {$first->version_number} restored as the draft")
        ->assertNoJavaScriptErrors();

    $page->refresh();
    expect($page->draftVersion->get('blocks')[0]['data']['heading'])->toBe('First words');
    visit('/about')->assertSee('Second words');

    app(ContentPublisher::class)->publish($this->admin, $page->fresh());
    visit('/about')->assertSee('First words');
});

test('the public website works on a phone', function () {
    $design = app(SiteDesignService::class);
    $document = $design->draft();
    $document['menus'] = [['id' => (string) Str::uuid(), 'name' => 'Main', 'items' => [
        ['id' => (string) Str::uuid(), 'type' => 'url', 'url' => '/pricing', 'label' => 'Pricing', 'new_tab' => false],
    ]]];
    $document['header']['menu'] = $document['menus'][0]['id'];
    $design->saveDraft($this->admin, $document, $design->state()->lock_version, 'test');
    $design->publish($this->admin, $design->state()->lock_version);
    publishedPage($this->admin, 'welcome', [['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => 'Hello from a phone']]]);

    // 10. Verify the public website on mobile.
    $phone = visit('/welcome')->on()->iPhone15()
        ->assertSee('Hello from a phone')
        ->assertNotPresent('#site-mobile-menu')
        ->click('Open menu')
        ->assertVisible('#site-mobile-menu a:has-text("Pricing")')
        ->keys('#site-mobile-menu a:has-text("Pricing")', 'Escape')
        ->assertNotPresent('#site-mobile-menu')
        ->assertNoJavaScriptErrors();

    // No sideways scrolling.
    $phone->assertScript('document.documentElement.scrollWidth <= window.innerWidth', true);
});

/**
 * @param  list<array<string, mixed>>  $blocks
 */
function publishedPage(User $actor, string $slug, array $blocks): Page
{
    $page = app(ContentDraftService::class)->create($actor, Page::class, ['title' => Str::headline($slug), 'slug' => $slug, 'blocks' => $blocks]);

    app(ContentPublisher::class)->publish($actor, $page->fresh());

    return $page->fresh();
}

test('the export dialog keeps its buttons on the screen, however much there is to choose', function () {
    foreach (range(1, 20) as $number) {
        publishedPage($this->admin, "guide-{$number}", [['type' => 'hero', 'data' => ['variant' => 'centered', 'heading' => "Guide {$number}"]]]);
    }

    $this->actingAs($this->admin);

    foreach ([[1280, 720], [390, 700]] as [$width, $height]) {
        $dialog = visit('/admin/import-export')->resize($width, $height)
            ->press('Create export')
            ->click('label:has-text("Only what I choose")')
            ->assertSee('What to include')
            ->assertNoJavaScriptErrors();

        expect($dialog->wait(1)->script("() => document.querySelector('.fi-modal-open .fi-modal-footer').getBoundingClientRect().bottom <= innerHeight"))->toBeTrue();
    }
});
