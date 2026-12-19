<?php

namespace App\Filament\Pages\Auth;

use App\Models\User;
use App\Services\Auth\TwoFactorChallenge;
use Filament\Auth\Http\Responses\Contracts\LoginResponse;
use Filament\Auth\Pages\Login as BaseLogin;
use Filament\Facades\Filament;
use Filament\Support\Components\Attributes\Exposed;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * The admin sign-in. Two-factor is kept by Fortify, which Filament's page
 * does not know about, so an account that uses it answers the website's
 * two-factor question before it is signed in.
 */
class Login extends BaseLogin
{
    #[Exposed]
    public function authenticate(): ?LoginResponse
    {
        try {
            return parent::authenticate();
        } catch (TwoFactorRequired $required) {
            if (! session()->has('url.intended')) {
                redirect()->setIntendedUrl(Filament::getUrl());
            }

            $this->redirect(TwoFactorChallenge::start($required->user, (bool) ($this->data['remember'] ?? false))->getTargetUrl());

            return null;
        }
    }

    /**
     * Asked by Filament once the password is right, and before signing in.
     */
    protected function isUserAllowedToAccessPanel(Authenticatable $user): bool
    {
        $allowed = parent::isUserAllowedToAccessPanel($user);

        if ($allowed && $user instanceof User && TwoFactorChallenge::required($user)) {
            throw new TwoFactorRequired($user);
        }

        return $allowed;
    }
}
