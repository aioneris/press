<?php

namespace Aioneris\PressAi\Builds;

use RuntimeException;

/**
 * A build that was not started, with a reason the caller can act on.
 */
class BuildRefused extends RuntimeException
{
    public const NOT_IN_PLAN = 'not_in_plan';

    public const BUSY = 'busy';

    public const NO_OWNER = 'no_owner';

    public function __construct(public readonly string $reason, string $message, public readonly int $status)
    {
        parent::__construct($message);
    }

    public static function notInPlan(): self
    {
        return new self(self::NOT_IN_PLAN, 'This website’s plan does not include building with AI.', 403);
    }

    public static function busy(): self
    {
        return new self(self::BUSY, 'A website is already being built.', 409);
    }

    public static function noOwner(): self
    {
        return new self(self::NO_OWNER, 'No account here may build the website: it needs one that can create pages, edit the design and change settings.', 422);
    }
}
