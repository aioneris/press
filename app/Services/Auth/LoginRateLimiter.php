<?php

namespace App\Services\Auth;

use Illuminate\Http\Request;
use Laravel\Fortify\LoginRateLimiter as FortifyLoginRateLimiter;

/**
 * Fortify's login throttle, keyed on what was typed and the address.
 *
 * Fortify looks the account up by its "username" field to key the throttle
 * on it. Ours is "login" (an email or a phone number), which is not a column,
 * so that lookup is a failing query. MySQL and SQLite shrug it off, but on
 * PostgreSQL a failed query spoils the transaction it runs in. Not asking at
 * all gives the same key Fortify fell back to anyway.
 */
class LoginRateLimiter extends FortifyLoginRateLimiter
{
    /**
     * @return null
     */
    protected function resolveUser(Request $request)
    {
        return null;
    }
}
