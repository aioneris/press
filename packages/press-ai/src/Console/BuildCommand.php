<?php

namespace Aioneris\PressAi\Console;

use Aioneris\PressAi\Builds\BuildRefused;
use Aioneris\PressAi\Builds\StartBuild;
use Aioneris\PressAi\Models\Generation;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class BuildCommand extends Command
{
    protected $signature = 'press-ai:build
        {description : What the website is for, who it serves, the pages and the feel}
        {--publish : Publish the pages and design and make the new home page the homepage}
        {--owner= : Email of the account to build as (default: the first super admin)}
        {--now : Build in this process instead of on the press-ai queue}
        {--pictures= : drawn, stock (Pexels photos) or generated (OpenAI pictures); default from PRESS_AI_PICTURES}';

    protected $description = 'Build this website from a description with AI';

    public function handle(StartBuild $builds): int
    {
        $owner = null;

        if (filled($this->option('owner'))) {
            $owner = User::query()->where('email', $this->option('owner'))->first();

            if ($owner === null) {
                $this->components->error('No account has that email.');

                return self::FAILURE;
            }
        }

        try {
            $build = $builds->handle((string) $this->argument('description'), (bool) $this->option('publish'), $owner, (bool) $this->option('now'), $this->option('pictures') ?: null);
        } catch (BuildRefused $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        } catch (ValidationException $e) {
            $this->components->error((string) collect($e->errors())->flatten()->first());

            return self::FAILURE;
        }

        if ($build->status === Generation::QUEUED) {
            $this->components->info("Build {$build->id} is queued. Run a worker for it: php artisan queue:work press-ai --queue=press-ai --timeout=1800 --tries=1");

            return self::SUCCESS;
        }

        if ($build->status === Generation::FAILED) {
            $this->components->error((string) $build->error);

            return self::FAILURE;
        }

        $this->components->info("Build {$build->id} is done: ".($build->publish ? 'published.' : 'saved as drafts.'));
        $this->table(['Page', 'Address'], array_map(fn (array $page) => [$page['title'], '/'.$page['slug']], $build->result['pages'] ?? []));
        $this->line(sprintf('%s · %d requests · %d input (%d cached) and %d output tokens', $build->model, $build->requests, $build->input_tokens + $build->cached_input_tokens, $build->cached_input_tokens, $build->output_tokens));

        if ($build->pictures_generated > 0 || $build->stock_photos > 0) {
            $this->line(sprintf('Pictures: %d generated, %d stock photos; the rest drawn.', $build->pictures_generated, $build->stock_photos));
        }

        return self::SUCCESS;
    }
}
