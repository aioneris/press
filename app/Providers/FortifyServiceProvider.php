<?php

namespace App\Providers;

use App\Actions\Fortify\CreateNewUser;
use App\Actions\Fortify\ResetUserPassword;
use App\Actions\Fortify\UpdateUserPassword;
use App\Actions\Fortify\UpdateUserProfileInformation;
use App\Http\Controllers\Auth\MagicLinkController;
use App\Http\Responses\LogoutResponse;
use App\Http\Responses\RegisterResponse;
use App\Models\User;
use App\Services\Auth\LoginRateLimiter;
use App\Support\Features;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Laravel\Fortify\Contracts\LogoutResponse as LogoutResponseContract;
use Laravel\Fortify\Contracts\RegisterResponse as RegisterResponseContract;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter as FortifyLoginRateLimiter;

/**
 * Class FortifyServiceProvider.
 */
class FortifyServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->singleton(RegisterResponseContract::class, RegisterResponse::class);
        $this->app->singleton(LogoutResponseContract::class, LogoutResponse::class);
        $this->app->bind(FortifyLoginRateLimiter::class, LoginRateLimiter::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Fortify::createUsersUsing(CreateNewUser::class);
        Fortify::updateUserProfileInformationUsing(UpdateUserProfileInformation::class);
        Fortify::updateUserPasswordsUsing(UpdateUserPassword::class);
        Fortify::resetUserPasswordsUsing(ResetUserPassword::class);

        // Sign-in accepts an email or a phone number under the "login" field,
        // which is not a column, so the signed-in user's own password is
        // checked directly instead of looking the user up again.
        Fortify::confirmPasswordsUsing(fn (User $user, ?string $password): bool => is_string($password)
            && Hash::check($password, (string) $user->getAuthPassword()));

        RateLimiter::for('login', function (Request $request) {
            $throttleKey = Str::transliterate(Str::lower($request->input(Fortify::username())).'|'.$request->ip());

            return Limit::perMinute(5)->by($throttleKey);
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinute(5)->by($request->session()->get('login.id'));
        });

        /**
         * Fortify Routes
         */
        Fortify::twoFactorChallengeView(function () {
            return Inertia::render('auth/two-factor-challenge');
        });

        // One page for signing in and creating an account (?mode=register),
        // by password and/or by a code sent by email.
        Fortify::loginView(function (Request $request) {
            return Inertia::render('auth/login', [
                'mode' => $request->query('mode'),
                'canResetPassword' => Route::has('password.request') && Features::passwordSignIn(),
                'codeSentTo' => $request->session()->get(MagicLinkController::SESSION_EMAIL),
                'status' => $request->session()->get('status'),
            ]);
        });

        Fortify::registerView(fn () => redirect()->route('login', ['mode' => 'register']));

        Fortify::requestPasswordResetLinkView(function () {
            if (! Features::passwordSignIn()) {
                return redirect()->route('login', ['mode' => 'email']);
            }

            return Inertia::render('auth/forgot-password');
        });

        Fortify::verifyEmailView(function () {
            if (! Features::emailVerification()) {
                return redirect('/');
            }

            return Inertia::render('auth/verify-email');
        });

        // Fortify::resetPasswordView(function () {
        //     return Inertia::render('auth/reset-password');
        // });

        Fortify::confirmPasswordView(function () {
            return Inertia::render('auth/confirm-password');
        });

        Fortify::authenticateUsing(function (Request $request) {

            if (! Features::passwordSignIn()) {
                throw ValidationException::withMessages([
                    'login' => __('This site signs you in with a code sent by email.'),
                ]);
            }

            $request->validate([
                'login' => 'required|string',
                'password' => 'required|string',
            ]);

            $login = $request->input('login');
            $password = $request->input('password');

            $user = User::where('email', $login)
                ->orWhere('phone', $login)
                ->first();

            if ($user && Hash::check($password, $user->password)) {
                if ($reason = Features::signInBlockedReason($user)) {
                    throw ValidationException::withMessages(['login' => $reason]);
                }

                return $user;
            }

            return null;
        });

    }
}
