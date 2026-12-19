<?php

namespace App\Services\Automations;

use RuntimeException;

/**
 * The run carries on later: when its automation is switched on again
 * (held), or straight away in a new job because this one took long enough.
 */
final class RunPaused extends RuntimeException
{
    public function __construct(public readonly bool $held)
    {
        parent::__construct('The run is paused.');
    }
}
