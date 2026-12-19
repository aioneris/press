<?php

namespace App\Filament\Pages\Auth;

use App\Models\User;
use RuntimeException;

/**
 * Stops an admin sign-in whose password was right until the account's
 * two-factor question is answered.
 */
final class TwoFactorRequired extends RuntimeException
{
    public function __construct(public readonly User $user)
    {
        parent::__construct('Two-factor sign-in is required.');
    }
}
