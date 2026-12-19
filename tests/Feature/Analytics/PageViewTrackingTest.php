<?php

use App\Filament\Widgets\BillingOverview;
use App\Filament\Widgets\ContentQueue;
use App\Filament\Widgets\DevicesChart;
use App\Filament\Widgets\RecentActivity;
use App\Filament\Widgets\SiteOverview;
use App\Filament\Widgets\TopPages;
use App\Filament\Widgets\TrafficSourcesChart;
use App\Filament\Widgets\VisitorsChart;
use App\Models\Page;
use App\Models\PageView;
use App\Services\Analytics\AnalyticsReport;
use App\Support\Features;
use Filament\Facades\Filament;
use Livewire\Livewire;

const BROWSER = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 14_0) AppleWebKit/605.1.15 Safari/605.1.15';

beforeEach(function () {
    $this->page = publishContent(Page::class, pageInput(), cmsUser('editor'));
});

test('a public page view is recorded without personal data', function () {
    $this->withHeaders(['User-Agent' => BROWSER, 'Referer' => 'https://www.google.com/search?q=x'])->get('/about-us')->assertOk();

    $view = PageView::sole();

    expect($view->path)->toBe('/about-us')
        ->and($view->referrer_host)->toBe('google.com')
        ->and($view->device)->toBe('desktop')
        ->and($view->visitor)->toHaveLength(64)
        ->and($view->visitor)->not->toContain('127.0.0.1');
});

test('the same visitor gets the same id within a day', function () {
    $this->withHeaders(['User-Agent' => BROWSER])->get('/about-us');
    $this->withHeaders(['User-Agent' => BROWSER])->get('/about-us');

    expect(PageView::query()->distinct()->count('visitor'))->toBe(1)
        ->and(app(AnalyticsReport::class)->liveVisitors())->toBe(1);
});

test('internal referrers, bots, opt-outs, staff and errors are not counted', function () {
    $this->withHeaders(['User-Agent' => BROWSER, 'Referer' => 'http://localhost/blog'])->get('/about-us');
    expect(PageView::sole()->referrer_host)->toBeNull();
    PageView::query()->delete();

    $this->withHeaders(['User-Agent' => 'Googlebot/2.1 (+http://www.google.com/bot.html)'])->get('/about-us');
    $this->withHeaders(['User-Agent' => BROWSER, 'DNT' => '1'])->get('/about-us');
    $this->withHeaders(['User-Agent' => BROWSER, 'Sec-GPC' => '1'])->get('/about-us');
    $this->withHeaders(['User-Agent' => BROWSER, 'Sec-Purpose' => 'prefetch'])->get('/about-us');
    $this->withHeaders(['User-Agent' => BROWSER])->get('/does-not-exist');
    $this->actingAs(cmsUser('editor'))->withHeaders(['User-Agent' => BROWSER])->get('/about-us');

    expect(PageView::count())->toBe(0);
});

test('analytics can be switched off', function () {
    setSetting(Features::ANALYTICS, false);

    $this->withHeaders(['User-Agent' => BROWSER])->get('/about-us')->assertOk();

    expect(PageView::count())->toBe(0);
});

test('old views are pruned', function () {
    PageView::create(['path' => '/', 'visitor' => str_repeat('a', 64), 'device' => 'desktop', 'created_at' => now()->subDays(400)]);
    PageView::create(['path' => '/', 'visitor' => str_repeat('b', 64), 'device' => 'desktop', 'created_at' => now()->subDay()]);

    $this->artisan('analytics:prune')->assertSuccessful();

    expect(PageView::count())->toBe(1);
});

test('the report fills empty days and groups sources', function () {
    PageView::create(['path' => '/a', 'visitor' => str_repeat('a', 64), 'device' => 'mobile', 'referrer_host' => 'x.com', 'created_at' => now()]);
    PageView::create(['path' => '/a', 'visitor' => str_repeat('b', 64), 'device' => 'desktop', 'created_at' => now()]);
    PageView::create(['path' => '/b', 'visitor' => str_repeat('a', 64), 'device' => 'mobile', 'created_at' => now()->subDays(2)]);

    $report = app(AnalyticsReport::class);
    $daily = $report->daily(7);

    expect($daily['labels'])->toHaveCount(7)
        ->and(array_sum($daily['views']))->toBe(3)
        ->and(end($daily['visitors']))->toBe(2)
        ->and($report->sources(7))->toBe(['Direct' => 2, 'x.com' => 1])
        ->and($report->devices(7))->toMatchArray(['mobile' => 1, 'desktop' => 1])
        ->and($report->topPages(7)->first()->path)->toBe('/a');
});

test('the admin dashboard shows the analytics widgets', function () {
    Filament::setCurrentPanel(Filament::getPanel('admin'));
    $this->actingAs(cmsUser('administrator'));
    PageView::create(['path' => '/about-us', 'visitor' => str_repeat('a', 64), 'device' => 'desktop', 'created_at' => now()]);

    $this->get('/admin')->assertOk();

    Livewire::test(SiteOverview::class)->assertSee('Live visitors')->assertSee('Visitors today');
    Livewire::test(VisitorsChart::class)->assertOk()->set('filter', '7')->assertOk();
    Livewire::test(TrafficSourcesChart::class)->assertOk();
    Livewire::test(DevicesChart::class)->assertOk();
    Livewire::test(TopPages::class)->assertSee('/about-us');
    Livewire::test(ContentQueue::class)->assertSee('Nothing waiting');
    Livewire::test(RecentActivity::class)->assertOk();

    // Revenue is for super admins.
    expect(BillingOverview::canView())->toBeFalse();
    $this->actingAs(cmsUser('admin'));
    Livewire::test(BillingOverview::class)->assertSee('Active subscriptions');
});
