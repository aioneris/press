<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\TwoFactorChallenge;
use App\Support\Features;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Laravel\Socialite\AbstractUser as SocialiteAbstractUser;
use Laravel\Socialite\Contracts\User as SocialiteUser;
use Laravel\Socialite\Facades\Socialite;
use Throwable;

/**
 * Handles login, logout, and social authentication callbacks.
 */
class AuthenticatedSessionController extends Controller
{
    /**
     * Destroy an authenticated session.
     */
    public function destroy(Request $request): RedirectResponse
    {
        Auth::guard('web')->logout();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }

    /**
     * Redirect to a social authentication provider.
     */
    public function redirectToProvider(string $provider): RedirectResponse
    {
        abort_unless(Features::socialProviderAvailable($provider), 404);

        return Socialite::driver($provider)->redirect();
    }

    /**
     * Handle the callback from a social authentication provider.
     */
    public function handleProviderCallback(string $provider): RedirectResponse
    {
        abort_unless(Features::socialProviderAvailable($provider), 404);

        return $this->socialLoginCallback($provider);
    }

    private function socialLoginCallback(string $provider): RedirectResponse
    {
        try {
            /** @var SocialiteUser $providerUser */
            $providerUser = Socialite::driver($provider)->user();
        } catch (Throwable $e) {
            return redirect()->route('login')->withErrors([
                'login' => 'We could not complete your social login. Please try again.',
            ]);
        }

        $email = $this->providerEmail($providerUser);
        $providerId = (string) $providerUser->getId();
        $displayName = $providerUser->getName() ?: $providerUser->getNickname() ?: Str::before($email, '@');

        if (blank($email) || blank($providerId)) {
            return redirect()->route('login')->withErrors([
                'login' => 'Your social account did not provide the information required to sign in.',
            ]);
        }

        if (! $this->providerEmailIsVerified($provider, $providerUser)) {
            return redirect()->route('login')->withErrors([
                'login' => 'Your social account email must be verified before you can sign in.',
            ]);
        }

        $socialUser = User::query()
            ->where('oauth_provider', $provider)
            ->where('oauth_provider_id', $providerId)
            ->first();

        if (! $socialUser && ! Features::memberAccounts()) {
            return redirect()->route('login')->withErrors(['login' => 'Member sign-in is not available on this site.']);
        }

        if (! $socialUser) {
            $existingUser = User::query()->where('email', $email)->first();

            if ($existingUser) {
                return redirect()->route('login')->withErrors([
                    'login' => 'An account with that email already exists. Please sign in with your existing method first.',
                ]);
            }

            if (! Features::enabled(Features::REGISTRATION)) {
                return redirect()->route('login')->withErrors(['login' => 'New accounts are not open on this site.']);
            }

            // forceFill: email_verified_at is intentionally excluded from $fillable,
            // so a plain create() here would silently leave the new account unverified.
            $socialUser = new User;
            $socialUser->forceFill([
                'email' => $email,
                'name' => $displayName,
                'password' => bcrypt(Str::random(16)),
                'email_verified_at' => now(),
                'oauth_provider' => $provider,
                'oauth_provider_id' => $providerId,
                'waitlisted_at' => Features::registrationNeedsApproval() ? now() : null,
            ]);
            $socialUser->save();
        } else {
            $emailOwner = User::query()
                ->where('email', $email)
                ->whereKeyNot($socialUser->getKey())
                ->first();

            if ($emailOwner) {
                return redirect()->route('login')->withErrors([
                    'login' => 'That verified social email is already in use by another account.',
                ]);
            }

            $updates = [
                'name' => $providerUser->getName() ?: $providerUser->getNickname() ?: $socialUser->name,
                'email' => $email,
            ];

            if ($socialUser->email_verified_at === null) {
                $updates['email_verified_at'] = now();
            }

            // forceFill: email_verified_at is intentionally excluded from $fillable
            // so it can never be mass-assigned from request input elsewhere.
            $socialUser->forceFill($updates)->save();
        }

        if ($reason = Features::signInBlockedReason($socialUser)) {
            return $socialUser->isWaitlisted()
                ? redirect()->route('login')->with('status', $reason)
                : redirect()->route('login')->withErrors(['login' => $reason]);
        }

        if (TwoFactorChallenge::required($socialUser)) {
            return TwoFactorChallenge::start($socialUser, remember: false);
        }

        // Nobody asked for a cookie that outlives the visit, and signing in again takes one click.
        Auth::login($socialUser);
        request()->session()->regenerate();

        return redirect()->intended(route('dashboard', absolute: false));
    }

    /**
     * Checked against every listed provider in tests/Feature/Auth/SocialLoginTest.php,
     * including string-typed flags ("true"/"1"/"false") some providers send instead of
     * native booleans, and providers that omit verification fields entirely — both are
     * handled safely by filter_var()'s FILTER_VALIDATE_BOOLEAN/FILTER_NULL_ON_FAILURE
     * combination below, which defaults to "unverified" rather than mis-trusting the flag.
     */
    private function providerEmailIsVerified(string $provider, SocialiteUser $providerUser): bool
    {
        $rawUser = $this->providerRawUser($providerUser);

        if ($provider === 'github') {
            // Socialite's GitHub driver only returns an email from /user/emails when it is primary and verified.
            return filled($this->providerEmail($providerUser));
        }

        $verificationFlags = match ($provider) {
            'google' => [
                data_get($rawUser, 'verified_email'),
                data_get($rawUser, 'email_verified'),
            ],
            default => [
                data_get($rawUser, 'verified_email'),
                data_get($rawUser, 'email_verified'),
                data_get($rawUser, 'verified'),
            ],
        };

        foreach ($verificationFlags as $flag) {
            if (filter_var($flag, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true) {
                return true;
            }
        }

        return false;
    }

    private function providerEmail(SocialiteUser $providerUser): ?string
    {
        $email = $providerUser->getEmail();

        if (filled($email)) {
            return $email;
        }

        $rawUser = $this->providerRawUser($providerUser);
        $fallbackEmail = data_get($rawUser, 'mail') ?: data_get($rawUser, 'email');

        return filled($fallbackEmail) ? (string) $fallbackEmail : null;
    }

    /**
     * @return array<string, mixed>
     */
    private function providerRawUser(SocialiteUser $providerUser): array
    {
        if (! $providerUser instanceof SocialiteAbstractUser) {
            return [];
        }

        $rawUser = $providerUser->getRaw();

        return is_array($rawUser) ? $rawUser : [];
    }
}
