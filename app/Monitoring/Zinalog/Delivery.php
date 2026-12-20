<?php

namespace App\Monitoring\Zinalog;

/**
 * What became of one event sent to Zinalog.
 */
enum Delivery: string
{
    /** Zinalog answered {"status":"logged"}. */
    case Logged = 'logged';
    /** Not sent: switched off, not set up, or paused after an earlier failure. */
    case Skipped = 'skipped';
    /** Zinalog refused this event, or something other than Zinalog answered. Never retried. */
    case Rejected = 'rejected';
    /** 401 (key invalid, revoked or expired) or 403 (server address not allowed). */
    case Unauthorised = 'unauthorised';
    case RateLimited = 'rate_limited';
    /** Network failure, timeout or 5xx. */
    case Unreachable = 'unreachable';
}
