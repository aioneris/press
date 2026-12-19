<?php

namespace App\Services\Automations;

use RuntimeException;

/**
 * An action did not work out, in words for staff. The run is tried again.
 */
final class StepFailed extends RuntimeException {}
