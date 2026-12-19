<?php

namespace App\Services\Automations;

use RuntimeException;

/**
 * Another worker took the run over.
 */
final class RunTakenOver extends RuntimeException {}
