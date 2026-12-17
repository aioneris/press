<?php

namespace Aioneris\PressAi\Jobs;

use Aioneris\PressAi\LanguageModels\LanguageModelException;
use Aioneris\PressAi\LanguageModels\LanguageModelManager;
use Aioneris\PressAi\Models\Generation;
use Aioneris\PressAi\Pictures\Picture;
use Aioneris\PressAi\SiteBuilder\SiteGenerator;
use Aioneris\PressAi\SiteBuilder\SitePlanner;
use Aioneris\PressAi\SiteBuilder\Usage;
use App\Models\Page;
use App\Templates\StarterHomepage;
use App\Templates\TemplateInstaller;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Builds a site in the background and installs it through the core's
 * TemplateInstaller: as drafts, unless the person chose to publish.
 *
 * Runs once (no retries: a retry would pay for the whole site again) on
 * the press-ai queue connection, whose retry window is longer than the job.
 */
class GenerateSite implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout;

    public bool $failOnTimeout = true;

    public function __construct(public Generation $generation)
    {
        $this->timeout = (int) config('press-ai.queue.timeout', 1800);
        $this->onConnection(config('press-ai.queue.connection'));
        $this->onQueue(config('press-ai.queue.name'));
    }

    public function handle(SiteGenerator $generator, LanguageModelManager $models, TemplateInstaller $installer, StarterHomepage $starter): void
    {
        $generation = $this->generation->fresh();

        // Started already, or cancelled: never build (and pay for) a site twice.
        if ($generation === null || $generation->status !== Generation::QUEUED) {
            return;
        }

        $user = $generation->user;

        if ($user === null) {
            $this->finishFailed($generation, 'The account that asked for this site no longer exists.');

            return;
        }

        $generation->forceFill(['status' => Generation::RUNNING, 'started_at' => now(), 'step' => 'Starting', 'progress' => 1])->save();
        $usage = new Usage;

        try {
            $output = $generator->generate(
                $models->driver(),
                $generation->description,
                $usage,
                function (string $step, int $percent) use ($generation): void {
                    $generation->forceFill(['step' => $step, 'progress' => $percent])->save();
                },
                $generation->pictures,
            );
            $pictures = $output['pictures'];

            $installed = DB::transaction(function () use ($installer, $starter, $user, $output, $generation) {
                // A published site takes over from the starter homepage while nobody
                // has edited it, so its home page gets the address. Media files go
                // only after the commit, so a failed install loses nothing.
                if ($generation->publish) {
                    $starter->removeIfUntouched($user);
                }

                return $installer->install($user, $output['template'], [
                    'conflicts' => TemplateInstaller::RENAME,
                    'design' => true,
                    'homepage' => $generation->publish,
                    'publish' => $generation->publish,
                ]);
            });
        } catch (LanguageModelException $e) {
            $this->discard($pictures ?? []);
            report($e);
            $generation->recordUsage($usage);
            $this->finishFailed($generation, $e->getMessage());

            return;
        } catch (ValidationException $e) {
            $this->discard($pictures ?? []);
            report($e);
            $generation->recordUsage($usage);
            $this->finishFailed($generation, 'The site could not be saved: '.collect($e->errors())->flatten()->first());

            return;
        } catch (AuthorizationException) {
            $this->discard($pictures ?? []);
            $generation->recordUsage($usage);
            $this->finishFailed($generation, 'Your account is no longer allowed to change the website.');

            return;
        } catch (Throwable $e) {
            $this->discard($pictures ?? []);
            report($e);
            $generation->recordUsage($usage);
            $this->finishFailed($generation, 'Something went wrong while building the site. Nothing was saved.');

            return;
        }

        $pages = [];
        foreach ($output['plan']['pages'] as $page) {
            $slug = $installed['renamed'][$page['slug']] ?? $page['slug'];
            $record = Page::query()->where('draft_slug', $slug)->latest('id')->first();

            if ($record !== null) {
                $pages[] = ['id' => $record->getKey(), 'title' => $page['title'], 'slug' => $slug, 'home' => $page['key'] === SitePlanner::HOME];
            }
        }

        $generation->recordUsage($usage);
        $generation->forceFill([
            'status' => Generation::COMPLETED,
            'step' => null,
            'progress' => 100,
            'finished_at' => now(),
            'result' => [
                'pages' => $pages,
                'homepage' => $installed['homepage'],
                'renamed' => $installed['renamed'],
                'dropped' => $output['dropped'],
                'preset' => $output['plan']['preset'],
                'theme' => $output['plan']['theme'],
            ],
        ])->save();
    }

    /**
     * Called by the worker when the job dies (for example, it ran too long).
     */
    public function failed(?Throwable $exception): void
    {
        $generation = $this->generation->fresh();

        if ($generation !== null && $generation->inProgress()) {
            $this->finishFailed($generation, 'Building the site took too long and was stopped. Nothing was saved.');
        }
    }

    /**
     * Pictures the install did not take (it failed before them) are deleted.
     *
     * @param  array<string, Picture>  $pictures
     */
    private function discard(array $pictures): void
    {
        foreach ($pictures as $picture) {
            $picture->discard();
        }
    }

    private function finishFailed(Generation $generation, string $message): void
    {
        $generation->forceFill([
            'status' => Generation::FAILED,
            'step' => null,
            'error' => $message,
            'finished_at' => now(),
        ])->save();
    }
}
