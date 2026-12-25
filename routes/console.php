<?php

use App\Jobs\ExportWebsite;
use App\Jobs\QueueHeartbeat;
use App\Models\AccountEvent;
use App\Services\Analytics\AnalyticsReport;
use App\Services\Automations\Automations;
use App\Services\Billing\WebhookService;
use App\Services\Comments\Comments;
use App\Services\Newsletter\Newsletters;
use App\Services\Operations\HealthChecks;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('billing:webhooks:retry {--max-retries=3}', function (WebhookService $webhookService) {
    $webhookService->retryFailedWebhooks((int) $this->option('max-retries'));

    $this->info('Failed billing webhooks retry pass completed.');
})->purpose('Retry failed billing webhook logs');

Schedule::command('billing:webhooks:retry')->everyFiveMinutes()->withoutOverlapping();

Schedule::command('content:publish-scheduled')->everyMinute()->withoutOverlapping()->onOneServer();
// Newsletters whose time has come.
Schedule::call(fn () => app(Newsletters::class)->startDue())->everyMinute()->name('newsletter:start-due')->withoutOverlapping(5)->onOneServer();
// Apps: automations that are due, and what the queue missed. The lock ends by itself if a run is cut short.
Schedule::command('app:automations')->everyMinute()->withoutOverlapping(5)->onOneServer();
Schedule::call(fn () => app(Automations::class)->prune())->dailyAt('04:45')->name('app:prune-automations')->onOneServer();

Schedule::command('content:prune-revisions')->daily()->onOneServer();

// Rebuild the site search index nightly, in case anything slipped past the events.
Schedule::command('cms:search-index')->dailyAt('03:30')->withoutOverlapping()->onOneServer();

// Delete form submissions older than each form keeps them.
Schedule::command('forms:prune-submissions')->dailyAt('03:45')->onOneServer();

Artisan::command('analytics:prune', function (AnalyticsReport $report) {
    $this->info($report->prune().' old page views deleted.');
})->purpose('Delete page views older than the analytics retention period');

Schedule::command('analytics:prune')->daily()->onOneServer();

// Website exports are kept for a week (Settings > Import and export).
Schedule::call(fn () => ExportWebsite::prune())->dailyAt('04:00')->name('cms:prune-exports')->onOneServer();

// Members' account activity is kept for 90 days.
Schedule::command('model:prune', ['--model' => [AccountEvent::class]])->dailyAt('04:15')->onOneServer();

Schedule::command('billing:renewals')->dailyAt('08:00')->withoutOverlapping()->onOneServer();

// Commenters' IP addresses and browsers are only kept while they help deal with spam.
Schedule::call(fn () => app(Comments::class)->forgetOldDetails())->dailyAt('04:30')->name('comments:forget-old-details')->onOneServer();

// Keeps the "update available" badge in the admin current without calling GitHub on page loads.
Schedule::command('cms:update --check')->hourly()->withoutOverlapping()->onOneServer();

// Heartbeats for the System health checks: one proves the scheduler runs, the other that a queue worker picks up jobs.
Schedule::call(fn () => HealthChecks::recordSchedulerHeartbeat())->everyMinute()->name('health:scheduler-heartbeat');
Schedule::job(new QueueHeartbeat)->everyFiveMinutes()->name('health:queue-heartbeat');

Artisan::command('cms:health', function (HealthChecks $health) {
    $checks = $health->run();
    $this->table(['Check', 'Status', 'Details'], array_map(fn (array $check) => [$check['label'], strtoupper($check['status']), $check['message']], $checks));

    return collect($checks)->contains(fn (array $check) => $check['status'] === 'failed') ? 1 : 0;
})->purpose('Check the database, cache, storage, scheduler, queue and SSR (exits with 1 when something failed)');
