<?php

namespace App\Services\Billing;

use RuntimeException;
use Throwable;

/**
 * A plan could not be ended with its payment provider, so the account that
 * has it was not deleted. The message is safe to show.
 */
class PlanNotEnded extends RuntimeException
{
    public static function because(Throwable $reason): self
    {
        return new self(__('The account was not deleted, because its paid plan could not be ended. Try again in a few minutes.'), previous: $reason);
    }
}
