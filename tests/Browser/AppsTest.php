<?php

use App\Filament\Pages\SetUp;
use App\Models\AppRecord;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\Page;
use App\Models\User;
use App\Services\Apps\Records;
use App\Services\Collections\Collections;
use App\Support\Features;
use Illuminate\Support\Facades\Vite;

/*
| The job board in a real browser: Carol applies for Alice's job, Alice
| moves the application along, and Bob, who runs another company, sees
| none of it.
*/

beforeEach(function () {
    Vite::useHotFile(storage_path('framework/testing/no-vite-hot-file'));
    setSetting(SetUp::SETTING, 'true');
    jobBoard();
    $this->alice = appMember('employer');
    $this->bob = appMember('employer');
    $this->carol = appMember('candidate');
    publishJob($this->alice);
    publishJob($this->bob, 'Driver');

    $editor = cmsUser('editor');
    $fields = ['title', 'city', 'salary'];
    $screen = fn (string $title, string $slug, string $role, array $blocks) => publishContent(Page::class, pageInput([
        'title' => $title, 'slug' => $slug, 'visibility' => 'signed_in', 'app_roles' => [$role], 'blocks' => $blocks,
    ]), $editor);
    $screen('Applications', 'desk', 'employer', [
        ['type' => 'record_detail', 'data' => ['collection' => 'applications'], 'settings' => ['anchor' => 'one']],
        ['type' => 'record_list', 'data' => ['collection' => 'applications', 'scope' => 'all', 'variant' => 'table', 'field_keys' => ['job'], 'empty_text' => 'No applications yet.', 'status_filter' => true], 'settings' => ['anchor' => 'inbox']],
        ['type' => 'record_form', 'data' => ['collection' => 'jobs', 'heading' => 'Offer a job', 'field_keys' => $fields], 'settings' => ['anchor' => 'offer']],
    ]);
    $screen('My applications', 'my-applications', 'candidate', [
        ['type' => 'record_detail', 'data' => ['collection' => 'applications'], 'settings' => ['anchor' => 'one']],
        ['type' => 'record_list', 'data' => ['collection' => 'applications', 'scope' => 'mine', 'field_keys' => ['job']], 'settings' => ['anchor' => 'mine']],
        ['type' => 'record_form', 'data' => ['collection' => 'applications', 'heading' => 'Apply', 'success_message' => 'We have your application.']],
    ]);
});

function signInAs(User $user): void
{
    test()->flushSession();
    auth()->forgetGuards();
    test()->actingAs($user);
}

test('a candidate applies, the employer answers, and another employer sees nothing', function () {
    $job = Entry::query()->where('published_title', 'Baker')->value('id');
    signInAs($this->carol);
    $page = visit('/my-applications')->assertSee('Nothing here yet.')->assertNoJavaScriptErrors();

    // A mistake keeps what was typed.
    $page->fill('textarea[name=letter]', 'I bake.')->click('Send')->wait(1)->assertSee('The Your name field is required')
        ->assertValue('textarea[name=letter]', 'I bake.')->assertDontSee('We have your application.');
    $page->select('select[name=job]', (string) $job)->fill('input[name=name]', 'Carol')->click('Send')->wait(2)
        ->assertSee('We have your application.')->assertValue('input[name=name]', '')->assertNoJavaScriptErrors();
    $record = AppRecord::query()->sole();
    expect($record->user_id)->toBe($this->carol->getKey());

    // Opened from the list and changed. Moving it along is not up to Carol.
    $page->click('#mine h2 a')->wait(1)->assertSee('Received')->click('Edit')->fill('#one input[name=name]', 'Carol C.')->click('Save changes')->wait(1)
        ->assertSee('Changes saved.')->assertSee('Carol C.')->assertDontSee('Shortlist');

    signInAs($this->alice);
    $desk = visit('/desk')->assertSee('Carol C.')->click('#inbox th a')->wait(1)->assertSee('I bake.')->click('#one button:first-of-type')->wait(1)
        ->assertSee('Status changed.')->assertSee('Shortlisted')->assertNoJavaScriptErrors();
    expect($record->fresh()->status)->toBe('shortlisted')
        ->and($desk->resize(375, 800)->wait(1)->script('() => document.documentElement.scrollWidth - window.innerWidth'))->toBeLessThanOrEqual(0);

    signInAs($this->bob);
    visit('/desk')->assertSee('No applications yet.')->assertDontSee('Carol');
    visit('/desk?applications='.$record->getKey())->assertSee('This is not here.')->assertDontSee('Carol');
});

test('an employer offers a job, which waits for an editor', function () {
    signInAs($this->alice);
    visit('/desk')->fill('#offer input[name=title]', 'Cook')->fill('#offer input[name=city]', 'Abuja')->fill('#offer input[name=salary]', '1200.50')
        ->click('Send for approval')->wait(2)->assertSee('It goes on the website once it is approved.')->assertNoJavaScriptErrors();

    $entry = ContentCollection::query()->where('key', 'jobs')->sole()->entries()->latest('id')->first();
    expect($entry->isLive())->toBeFalse()->and($entry->author_id)->toBe($this->alice->getKey())
        ->and($entry->draftVersion->get('values'))->toMatchArray(['city' => 'Abuja', 'salary' => 120050]);
});

test('members look after their own account', function () {
    setSetting('features.enable_two_factor_auth', 'true');
    signInAs($this->carol);
    $page = visit('/account')->assertSee('My applications')->assertDontSee('Offer a job')->assertNoJavaScriptErrors();

    $page->click('Add')->wait(1)->assertSee('You now have the role')->assertSee('Applications');
    $page->fill('input[name=name]', 'Carol New')->click('#profile button')->wait(1)->assertSee('Carol New ·');
    $page->click('Set up')->wait(1)->assertSee('Scan this')->assertPresent('#two-factor svg');
    expect($page->resize(375, 800)->wait(1)->script('() => document.documentElement.scrollWidth - window.innerWidth'))->toBeLessThanOrEqual(0);

    $page->fill('input[name=confirm]', 'password')->click('Delete my account')->wait(2);
    expect($this->carol->fresh()->trashed())->toBeTrue()->and(Features::apps())->toBeTrue();
});

test('staff make an automation, switch it on, and the member reads the message', function () {
    $applications = ContentCollection::query()->where('key', 'applications')->sole();
    signInAs(cmsUser('administrator'));
    $page = visit('/admin/automations/create')->assertNoJavaScriptErrors();
    $page->fill('#form\\.name', 'Tell the candidate')->select('#form\\.collection_id', (string) $applications->getKey())->wait(2)
        ->select('#form\\.trigger\\.type', 'date')->wait(1)->assertSee('How long')->assertValue('#form\\.trigger\\.amount', '1')
        ->select('#form\\.trigger\\.type', 'status_changed')->wait(1)->assertDontSee('How long')
        ->click('Add a condition')->wait(1)
        ->select('[id^="form.conditions."][id$=".field"]', '@status')->wait(1)
        ->select('[id^="form.conditions."][id$=".op"]', 'is')->wait(1)
        ->select('[id^="form.conditions."][id*="value"]', 'shortlisted')
        ->click('Add something to do')->wait(1)->click('Leave a message in their account')->wait(2)
        ->fill('[id^="form.actions."][id$=".message"]', 'Good news, {{name}}.');
    $page->click('button[id^="form.actions."][id$=".to"]')->wait(1)->click('.fi-fo-builder .fi-select-input-option >> text=The member it belongs to')->wait(1)->assertNoJavaScriptErrors();
    expect($page->resize(375, 800)->wait(1)->script('() => document.documentElement.scrollWidth - window.innerWidth'))->toBeLessThanOrEqual(0);
    $page->resize(1280, 900)->click('#form button[type=submit]')->wait(2)->assertSee('It is off.');
    $page->click('Switch on')->wait(1)->click('.fi-modal-window button[type=submit]')->wait(2)->assertSee('It is on.')->assertNoJavaScriptErrors();

    $record = applyFor($this->carol, Entry::query()->where('published_title', 'Baker')->sole());
    app(Records::class)->move($this->alice, $record, 'shortlist', $record->lock_version);
    $page->click('History')->wait(2)->assertSee('Done')->click('Details')->wait(1)->assertSee('What it did')->assertNoJavaScriptErrors();

    signInAs($this->carol);
    visit('/account')->assertSee("Good news, {$this->carol->name}.")->click('Mark all as read')->wait(1)->assertDontSee('Mark all as read')->assertNoJavaScriptErrors();
});

test('a dashboard draws the visitor\'s own totals, and downloads the same numbers', function () {
    $orders = app(Collections::class)->create(cmsUser('administrator'), [
        'name' => 'Orders', 'singular' => 'Order', 'key' => 'orders', 'kind' => 'record',
        'fields' => [['key' => 'amount', 'label' => 'Amount', 'type' => 'money', 'currency' => 'USD']],
        'app' => ['access' => ['view' => ['owner'], 'create' => ['role:candidate']], 'statuses' => [['label' => 'New'], ['label' => 'Being prepared'], ['label' => 'Delivered']]],
    ]);

    foreach ([[$this->carol, 0, 120], [$this->carol, 0, 80], [$this->carol, 2, 310], [$this->carol, 3, 45], [$this->carol, 7, 220.5], [$this->bob, 1, 99999]] as $index => [$person, $months, $amount]) {
        $person->appRoles()->syncWithoutDetaching($this->carol->appRoles->modelKeys());
        $record = app(Records::class)->create($person->fresh(), $orders->fresh(), ['amount' => (int) ($amount * 100)]);
        $record->forceFill(['created_at' => now()->startOfMonth()->subMonths($months)->addHours(12), 'status' => $index % 2 ? 'delivered' : 'new'])->save();
    }

    $chart = fn (string $heading, array $data) => ['type' => 'record_chart', 'data' => ['collection' => 'orders', 'heading' => $heading] + $data];
    publishContent(Page::class, pageInput(['title' => 'Numbers', 'slug' => 'numbers', 'blocks' => [
        ['type' => 'record_numbers', 'data' => ['collection' => 'orders', 'items' => [['label' => 'All orders', 'measure' => 'count'], ['label' => 'New this month', 'measure' => 'count', 'period' => 'month'], ['label' => 'Spent', 'measure' => 'sum', 'field' => 'amount'], ['label' => 'Average order', 'measure' => 'average', 'field' => 'amount']]]],
        $chart('Spent by month', ['measure' => 'sum', 'field' => 'amount', 'download' => true]),
        $chart('Orders over time', ['variant' => 'line', 'unit' => 'month', 'steps' => 24]),
        $chart('By status', ['group' => '_status']),
        $chart('As a table', ['variant' => 'table', 'group' => '_status', 'measure' => 'sum', 'field' => 'amount']),
    ]]), cmsUser('editor'));

    signInAs($this->carol);
    $page = visit('/numbers')->assertSee('$775.50')->assertSee('$155.10')->assertDontSee('99,999')->assertNoJavaScriptErrors();
    $page->script('() => { const plot = document.querySelector("[role=img] .touch-pan-y"); const box = plot.getBoundingClientRect(); plot.dispatchEvent(new PointerEvent("pointermove", { bubbles: true, clientX: box.right - 5, clientY: box.top + 5 })); }');
    $page->wait(1)->assertSeeIn('[role=img] .shadow-site', '$200');
    $page->click('Show the numbers')->assertSee('Total');

    $page->script('() => { const make = URL.createObjectURL; URL.createObjectURL = (blob) => { blob.text().then((text) => (window.saved = text)); return make(blob); }; }');
    $csv = $page->click('Download as CSV')->wait(1)->script('() => window.saved');
    expect($csv)->toContain('Month,"Amount, sum (USD)"')->toContain(now()->isoFormat('MMMM YYYY').',200')->toContain('Total,775.5');

    expect($page->resize(375, 800)->wait(1)->script('() => document.documentElement.scrollWidth - window.innerWidth'))->toBeLessThanOrEqual(0);
});
