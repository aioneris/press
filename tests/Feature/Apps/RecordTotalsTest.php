<?php

use App\Filament\Resources\ContentCollectionResource\Pages\EditCollection;
use App\Filament\Resources\PageResource\Pages\CreatePage;
use App\Filament\Resources\PageResource\Pages\EditPage;
use App\Models\AppRecord;
use App\Models\AppRecordValue;
use App\Models\ContentCollection;
use App\Models\Page;
use App\Models\User;
use App\Services\Apps\RecordQuery;
use App\Services\Apps\Records;
use App\Services\Apps\RecordTotals;
use App\Services\Collections\Collections;
use App\Support\Features;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;

/*
| Numbers and charts. Employers take orders, candidates place them: each
| person's totals hold only the orders they may see.
*/

beforeEach(function () {
    $this->travelTo(Carbon::parse('2026-12-16 12:00:00')); // A Wednesday.
    jobBoard();
    $this->admin = cmsUser('administrator');
    $this->orders = app(Collections::class)->create($this->admin, [
        'name' => 'Orders', 'singular' => 'Order', 'key' => 'orders', 'kind' => 'record',
        'fields' => [
            ['key' => 'amount', 'label' => 'Amount', 'type' => 'money', 'currency' => 'USD'],
            ['key' => 'hours', 'label' => 'Hours', 'type' => 'number', 'see' => ['role:employer']],
            ['key' => 'size', 'label' => 'Size', 'type' => 'choice', 'options' => [['label' => 'Small', 'value' => 'small'], ['label' => 'Large', 'value' => 'large']]],
            ['key' => 'paid', 'label' => 'Paid', 'type' => 'boolean'],
            ['key' => 'due', 'label' => 'Due', 'type' => 'date'],
            ['key' => 'starts', 'label' => 'Starts', 'type' => 'datetime'],
            ['key' => 'margin', 'label' => 'Margin', 'type' => 'money', 'currency' => 'USD', 'public' => false],
        ],
        'app' => [
            'access' => ['view' => ['owner', 'role:employer'], 'create' => ['role:candidate'], 'update' => ['owner'], 'delete' => ['owner']],
            'statuses' => [['label' => 'New'], ['label' => 'Done']],
        ],
    ]);
    $this->alice = appMember('employer');
    $this->carol = appMember('candidate');
    $this->dave = appMember('candidate');
    $this->totals = app(RecordTotals::class);
});

/**
 * An order as staff would save it, made at a moment.
 *
 * @param  array<string, mixed>  $values
 */
function order(User $owner, array $values = [], string $made = '2026-12-16 12:00:00', string $status = 'new'): AppRecord
{
    $record = app(Records::class)->create($owner, test()->orders->fresh(), []);
    $record->forceFill(['values' => $values + $record->values, 'created_at' => $made, 'status' => $status])->save();
    app(Records::class)->rebuild(test()->orders->fresh());

    return $record->fresh();
}

/**
 * @return array<string, mixed>|null
 */
function chartFor(?User $viewer, array $ask, array $within = []): ?array
{
    return app(RecordTotals::class)->groups(test()->orders->fresh(), $viewer, $ask + ['measure' => 'count', 'group' => '_made', 'unit' => 'month', 'steps' => 3, 'direction' => 'past'], $within);
}

function numberFor(?User $viewer, array $ask, array $within = []): ?string
{
    return app(RecordTotals::class)->number(test()->orders->fresh(), $viewer, $ask + ['measure' => 'count'], $within)['text'] ?? null;
}

test('a member\'s totals never include other members\' records', function () {
    order($this->carol, ['amount' => 1000, 'size' => 'small']);
    order($this->carol, ['amount' => 2550, 'size' => 'large'], status: 'done');
    order($this->dave, ['amount' => 99900, 'size' => 'large']);

    foreach ([[$this->carol, '2', '$35.50', [1, 1]], [$this->dave, '1', '$999', [1, 0]], [$this->alice, '3', '$1,034.50', [2, 1]], [$this->admin, '3', '$1,034.50', [2, 1]], [appMember(), '0', '$0', [0, 0]], [null, '0', '$0', [0, 0]]] as [$viewer, $count, $sum, $statuses]) {
        $chart = chartFor($viewer, ['group' => '_status']);

        expect(numberFor($viewer, []))->toBe($count)
            ->and(numberFor($viewer, ['measure' => 'sum', 'field' => 'amount']))->toBe($sum)
            ->and(array_map(intval(...), array_column($chart['rows'], 'value')))->toBe($statuses)
            // The total, the list and the number are the same.
            ->and($chart['total']['text'])->toBe($count)
            ->and((string) app(RecordQuery::class)->paginate($this->orders, $viewer)->total())->toBe($count);
    }

    expect(numberFor($this->alice, [], ['mine' => true]))->toBe('0')->and(numberFor($this->carol, [], ['mine' => true]))->toBe('2');
});

test('the measures are right, and empty ones say so', function () {
    order($this->carol, ['amount' => 1000]);
    order($this->carol, ['amount' => 2001]);
    order($this->carol); // No amount: not a zero.
    $of = fn (string $measure, array $more = []) => numberFor($this->carol, ['measure' => $measure, 'field' => 'amount'] + $more);

    expect($of('sum'))->toBe('$30.01')->and($of('average'))->toBe('$15.01')->and($of('min'))->toBe('$10')->and($of('max'))->toBe('$20.01')
        ->and($of('average', ['status' => 'done']))->toBe('–')->and($of('sum', ['status' => 'done']))->toBe('$0');

    $chart = chartFor($this->carol, ['group' => '_status', 'measure' => 'average', 'field' => 'amount']);
    expect($chart['rows'][0])->toMatchArray(['label' => 'New', 'value' => 15.01, 'text' => '$15.01'])
        ->and($chart['rows'][1]['value'])->toBeNull()
        ->and($chart['total'])->toMatchArray(['label' => 'Average of all', 'text' => '$15.01'])
        ->and($chart['measure_label'])->toBe('Amount, average')->and($chart['currency'])->toBe('USD')
        ->and(chartFor($this->carol, ['group' => '_status', 'measure' => 'sum', 'field' => 'amount', 'status' => 'done'])['empty'])->toBeTrue();
});

test('fields a person may not see are never added up for them', function () {
    order($this->carol, ['hours' => 3.5, 'margin' => 500]);
    order($this->dave, ['hours' => 2]);
    $hours = ['measure' => 'sum', 'field' => 'hours'];

    expect(numberFor($this->alice, $hours))->toBe('5.5')->and(numberFor($this->admin, $hours))->toBe('5.5')
        ->and(numberFor($this->carol, $hours))->toBe('0')
        ->and(chartFor($this->carol, $hours + ['group' => '_status'])['empty'])->toBeTrue()
        // Not on the website at all, not even for staff.
        ->and(numberFor($this->admin, ['measure' => 'sum', 'field' => 'margin']))->toBeNull();
});

test('a field seen on some records only counts those', function () {
    $applications = ContentCollection::query()->where('key', 'applications')->sole();
    $erin = appMember('employer', 'candidate');
    $mine = applyFor($this->carol, publishJob($erin));
    $other = applyFor($erin, publishJob($this->alice, 'Driver'));

    foreach ([[$mine, 8], [$other, 2]] as [$record, $score]) {
        $record->forceFill(['values' => ['score' => $score] + $record->values])->save();
    }

    app(Records::class)->rebuild($applications->fresh());
    $ask = ['measure' => 'sum', 'field' => 'score'];

    // Erin sees both applications, but the score only on the one for her own job.
    expect($this->totals->number($applications, $erin, ['measure' => 'count'])['text'])->toBe('2')
        ->and($this->totals->number($applications, $erin, $ask)['text'])->toBe('8')
        ->and($this->totals->number($applications, $this->carol, $ask)['text'])->toBe('0')
        ->and($this->totals->number($applications, $this->admin, $ask)['text'])->toBe('10');
});

test('days, weeks, months and years begin in the website\'s time zone', function () {
    setSetting('site.timezone', 'Africa/Lagos'); // One hour ahead of UTC.
    order($this->carol, made: '2026-11-30 22:59:59');
    order($this->carol, made: '2026-11-30 23:00:00'); // December already.
    order($this->carol, made: '2026-12-13 23:30:00'); // Monday.
    order($this->carol, made: '2026-12-15 23:30:00'); // Today.

    $months = chartFor($this->carol, []);
    expect(array_column($months['rows'], 'label'))->toBe(['October 2026', 'November 2026', 'December 2026'])
        ->and(array_column($months['rows'], 'text'))->toBe(['0', '1', '3'])->and($months['dates'])->toBeTrue()
        ->and(array_column(chartFor($this->carol, ['unit' => 'day'])['rows'], 'text'))->toBe(['1', '0', '1'])
        ->and(array_column(chartFor($this->carol, ['unit' => 'week', 'steps' => 2])['rows'], 'text'))->toBe(['0', '2'])
        ->and(array_column(chartFor($this->carol, ['unit' => 'year', 'steps' => 2])['rows'], 'text'))->toBe(['0', '4'])
        ->and(numberFor($this->carol, ['period' => 'today']))->toBe('1')
        ->and(numberFor($this->carol, ['period' => 'week']))->toBe('2')
        ->and(numberFor($this->carol, ['period' => 'month']))->toBe('3')
        ->and(numberFor($this->carol, ['period' => 'year']))->toBe('4');
});

test('charts go by date fields too, also ahead', function () {
    setSetting('site.timezone', 'America/New_York');
    order($this->carol, ['due' => '2026-12-16', 'starts' => '2026-12-17T02:00:00Z']); // Still the 16th in New York.
    order($this->carol, ['due' => '2026-12-18', 'starts' => '2026-12-18T15:00:00Z']);
    order($this->carol, ['due' => '2026-12-15']);
    $ahead = ['unit' => 'day', 'steps' => 3, 'direction' => 'coming'];

    expect(array_column(chartFor($this->carol, ['group' => 'due'] + $ahead)['rows'], 'text'))->toBe(['1', '0', '1'])
        ->and(array_column(chartFor($this->carol, ['group' => 'starts'] + $ahead)['rows'], 'text'))->toBe(['1', '0', '1'])
        ->and(numberFor($this->carol, ['period' => 'today', 'date' => 'due']))->toBe('1');
});

test('choices keep their order, and what fits none is still counted', function () {
    order($this->carol, ['size' => 'large', 'paid' => true]);
    order($this->carol, ['size' => 'gone', 'paid' => false]);
    order($this->carol, ['size' => null], status: 'gone');
    $rows = fn (string $group) => array_map(fn (array $row) => $row['label'].' '.$row['text'], chartFor($this->carol, ['group' => $group])['rows']);

    expect($rows('size'))->toBe(['Small 0', 'Large 1', 'Not set 2'])
        ->and($rows('_status'))->toBe(['New 2', 'Done 0', 'Not set 1'])
        ->and(array_slice($rows('paid'), 0, 1))->toBe(['Yes 1'])
        ->and(chartFor($this->carol, ['group' => 'size'])['total']['text'])->toBe('3');
});

test('numbers and choices are kept for totals without turning on filters', function () {
    order($this->carol, ['amount' => 1000, 'size' => 'small']);

    expect(AppRecordValue::query()->pluck('field_key')->all())->toContain('amount', 'size');
    // Still no way to filter a list by them.
    expect(app(RecordQuery::class)->paginate($this->orders, $this->carol, ['filters' => ['size' => ['is' => 'large']]])->total())->toBe(1);
});

test('the blocks show each person their own numbers, and are never cached', function () {
    order($this->carol, ['amount' => 1000]);
    order($this->dave, ['amount' => 5000]);
    appPage([
        ['type' => 'record_numbers', 'data' => ['collection' => 'orders', 'items' => [['label' => 'Orders', 'measure' => 'count'], ['label' => 'Worth', 'measure' => 'sum', 'field' => 'amount'], ['label' => 'Gone', 'measure' => 'sum', 'field' => 'weight'], ['label' => 'Gone too', 'measure' => 'count', 'status' => 'lost']]]],
        ['type' => 'record_chart', 'data' => ['collection' => 'orders', 'variant' => 'line', 'group' => '_status', 'download' => true]],
    ]);

    foreach ([[$this->carol, ['1', '$10']], [$this->dave, ['1', '$50']], [$this->alice, ['2', '$60']], [$this->carol, ['1', '$10']]] as [$viewer, $texts]) {
        $response = $this->actingAs($viewer)->get('/app')->assertOk();
        expect(array_column(shownBlock($response, 'record_numbers')['items'], 'text'))->toBe($texts)
            ->and(shownBlock($response, 'record_chart'))->toMatchArray(['variant' => 'bars', 'download' => 'orders-status', 'dates' => false])
            ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store');
    }

    auth()->logout();
    $response = $this->get('/app')->assertOk();
    expect(shownBlock($response, 'record_numbers'))->toBeNull()->and(shownBlock($response, 'record_chart'))->toBeNull();

    setSetting(Features::APPS, 'false');
    expect(shownBlock($this->actingAs($this->alice)->get('/app')->assertOk(), 'record_numbers'))->toBeNull();
});

test('a chart asks the database once, however many bars it has', function () {
    order($this->carol, ['amount' => 1000]);
    $queries = function (int $steps): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        chartFor($this->carol, ['unit' => 'day', 'steps' => $steps]);

        return count(array_filter(DB::getQueryLog(), fn (array $query) => str_contains($query['query'], 'bucket')));
    };

    expect($queries(2))->toBe(1)->and($queries(60))->toBe(1)
        ->and(chartFor($this->carol, ['unit' => 'day', 'steps' => 5000])['rows'])->toHaveCount(RecordTotals::MAX_STEPS);
});

test('staff make a dashboard from the collection and change it in the editor', function () {
    $this->actingAs($this->admin);
    Livewire::test(EditCollection::class, ['record' => $this->orders->getKey()])->callAction('dashboardPage');
    $page = Page::query()->where('draft_slug', 'orders-dashboard')->sole();

    expect(array_column($page->draftVersion->get('blocks'), 'type'))->toBe(['record_numbers', 'record_chart', 'record_chart'])
        ->and($page->draftVersion->get('visibility'))->toBe('signed_in');
    Livewire::test(EditPage::class, ['record' => $page->getKey()])->call('save')->assertHasNoFormErrors();
    expect($page->fresh()->draftVersion->get('blocks')[0]['data']['items'])->toHaveCount(4);

    $chart = fn (array $data) => Livewire::test(CreatePage::class)->fillForm(['title' => 'Sales', 'slug' => 'sales', 'blocks' => [
        (string) Str::uuid() => ['type' => 'record_chart', 'data' => ['collection' => 'orders', ...$data, 'variant' => 'line', 'scope' => 'all', 'group' => 'due', 'unit' => 'week', 'steps' => '8', 'direction' => 'past']],
    ]])->call('create');

    $chart(['measure' => 'sum'])->assertHasFormErrors();
    $chart(['measure' => 'sum', 'field' => 'amount'])->assertHasNoFormErrors();
    expect(Page::query()->where('draft_slug', 'sales')->sole()->draftVersion->get('blocks')[0]['data'])->toMatchArray(['measure' => 'sum', 'field' => 'amount', 'group' => 'due', 'steps' => 8]);
});

test('removing a field names the charts that use it', function () {
    appPage([['type' => 'record_numbers', 'data' => ['collection' => 'orders', 'items' => [['label' => 'Worth', 'measure' => 'sum', 'field' => 'amount']]]], ['type' => 'record_chart', 'data' => ['collection' => 'orders', 'group' => 'size']]]);
    $without = fn (string $key) => implode(' ', app(Collections::class)->impact($this->orders, array_values(array_filter($this->orders->fields(), fn (array $field) => $field['key'] !== $key))));

    expect($without('amount'))->toContain('Lists that use it: App')->and($without('size'))->toContain('Lists that use it: App')->and($without('paid'))->not->toContain('Lists that use it');
});
