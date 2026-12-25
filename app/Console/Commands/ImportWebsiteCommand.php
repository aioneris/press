<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Portability\ImportException;
use App\Services\Portability\SiteImporter;
use Illuminate\Console\Command;

/**
 * Import an export file from the command line, for sites too large to
 * move comfortably through the browser.
 */
class ImportWebsiteCommand extends Command
{
    protected $signature = 'cms:import
        {path : The export file (.zip)}
        {--user= : Email address of the super admin the import is made as}
        {--dry-run : Check the file and report, without changing anything}
        {--skip-existing : Leave out pages and posts whose address is taken (default: give them a new address)}
        {--overwrite : Replace pages and posts whose address is taken; what they had stays in their history}
        {--design : Replace the design}
        {--custom-css : With --design, replace the website’s custom CSS too}
        {--settings : Replace public settings}
        {--plans : Update subscription plans and prices}';

    protected $description = 'Import a Press by C export file (use --dry-run first)';

    public function handle(SiteImporter $importer): int
    {
        $user = User::query()->where('email', (string) $this->option('user'))->first();

        if ($user === null || ! $user->isSuperAdmin()) {
            $this->error('Give the email address of a super admin with --user.');

            return self::FAILURE;
        }

        if ($this->option('overwrite') && $this->option('skip-existing')) {
            $this->error('Use --overwrite or --skip-existing, not both.');

            return self::FAILURE;
        }

        try {
            $report = $importer->import($user, (string) $this->argument('path'), [
                'dry_run' => (bool) $this->option('dry-run'),
                'conflicts' => match (true) {
                    (bool) $this->option('overwrite') => SiteImporter::OVERWRITE,
                    (bool) $this->option('skip-existing') => SiteImporter::SKIP,
                    default => SiteImporter::RENAME,
                },
                'design' => (bool) $this->option('design'),
                'custom_css' => (bool) $this->option('custom-css'),
                'settings' => (bool) $this->option('settings'),
                'pricing' => (bool) $this->option('plans'),
            ]);
        } catch (ImportException $e) {
            foreach ($e->errors as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $created = collect($report['created'])->filter()->map(fn ($n, $kind) => "{$n} ".str_replace('_', ' ', $kind))->implode(', ');
        $this->line(($report['dry_run'] ? 'Would add: ' : 'Added: ').($created ?: 'nothing'));

        foreach ($report['renamed'] as $from => $to) {
            $this->line("  New address: {$from} → {$to}");
        }

        foreach ($report['updated'] as $line) {
            $this->line(($report['dry_run'] ? '  Would replace: ' : '  Replaced: ').$line);
        }

        foreach ($report['pricing'] as $line) {
            $this->line(($report['dry_run'] ? '  Would update: ' : '  Updated: ').$line);
        }

        if ($report['unchanged'] !== []) {
            $this->line('  Already the same: '.count($report['unchanged']));
        }

        foreach ($report['skipped'] as $line) {
            $this->line("  Left out: {$line}");
        }

        foreach ($report['warnings'] as $line) {
            $this->warn($line);
        }

        foreach ($report['errors'] as $line) {
            $this->error($line);
        }

        if (! $report['ok']) {
            $this->error('Nothing was imported.');

            return self::FAILURE;
        }

        $this->info($report['dry_run'] ? 'The file can be imported.' : 'Import finished.');

        return self::SUCCESS;
    }
}
