<?php

namespace App\Console\Commands;

use App\Services\Automations\DateTriggers;
use App\Services\Automations\Runner;
use Illuminate\Console\Command;

/**
 * Every minute: starts automations whose date came, tries again what
 * failed, and picks up what the queue missed.
 */
class RunAutomations extends Command
{
    protected $signature = 'app:automations';

    protected $description = 'Start automations that are due and pick up the ones that were missed';

    public function handle(DateTriggers $dates, Runner $runner): int
    {
        $dates->look();
        $runner->catchUp();

        return self::SUCCESS;
    }
}
