<?php

namespace App\Console\Commands;

use App\Models\Page;
use App\Models\User;
use App\Services\Portability\SiteExporter;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

/**
 * Export the website to a file from the command line, for sites too large
 * to move comfortably through the browser.
 */
class ExportWebsiteCommand extends Command
{
    protected $signature = 'cms:export
        {path : Where to write the export (.zip)}
        {--user= : Email address of the super admin the export is made as}
        {--pages= : Only these pages, by address and separated by commas: privacy,terms or docs/* or * for every page}
        {--design : Only the design, or the design with the pages of --pages}
        {--settings : Only the public settings, or those with the pages of --pages}
        {--plans : Only subscription plans and prices, or those with the pages of --pages}
        {--without-media : Leave the media files out}';

    protected $description = 'Export pages, posts, media and design to a file another Press by C website can import';

    public function handle(SiteExporter $exporter): int
    {
        $user = User::query()->where('email', (string) $this->option('user'))->first();

        if ($user === null || ! $user->isSuperAdmin()) {
            $this->error('Give the email address of a super admin with --user.');

            return self::FAILURE;
        }

        $path = (string) $this->argument('path');

        if (file_exists($path)) {
            $this->error("{$path} already exists.");

            return self::FAILURE;
        }

        $parts = ['design' => (bool) $this->option('design'), 'settings' => (bool) $this->option('settings'), 'pricing' => (bool) $this->option('plans')];
        $only = in_array(true, $parts, true) ? $parts : null;

        if (filled($this->option('pages'))) {
            $wanted = array_map(fn (string $address) => trim($address, " /\t"), explode(',', (string) $this->option('pages')));
            $ids = Page::query()->get(['id', 'published_slug', 'draft_slug'])
                ->filter(fn (Page $page) => Str::is($wanted, (string) ($page->published_slug ?? $page->draft_slug)))
                ->pluck('id')->values()->all();

            if ($ids === []) {
                $this->error('No page has that address.');

                return self::FAILURE;
            }

            $only = ['pages' => $ids, ...$parts];
            $this->line(count($ids).' pages.');
        }

        $temp = $exporter->export($user, ! $this->option('without-media'), $only);

        if (! @copy($temp, $path)) {
            @unlink($temp);
            $this->error("Could not write {$path}.");

            return self::FAILURE;
        }

        @unlink($temp);
        $this->info("Exported to {$path}.");

        return self::SUCCESS;
    }
}
