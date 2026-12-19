<?php

namespace App\Services\Auth;

use App\Models\User;
use Illuminate\Http\RedirectResponse;

/**
 * Sends a sign-in that proved the password, the email address or a social
 * account on to the two-factor question, for every way in that Fortify's own
 * form does not handle.
 */
final class TwoFactorChallenge
{
    public static function required(User $user): bool
    {
        return $user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null;
    }

    public static function start(User $user, bool $remember): RedirectResponse
    {
        // What Fortify's challenge page reads.
        session()->put(['login.id' => $user->getKey(), 'login.remember' => $remember]);

        return redirect()->route('two-factor.login');
    }
}
