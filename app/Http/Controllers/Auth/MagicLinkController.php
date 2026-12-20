<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Auth\EmailSignIn;
use App\Services\Auth\TwoFactorChallenge;
use App\Support\Features;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Email sign-in and sign-up: send a code (and link), then sign in with
 * either. The forms live on the combined sign-in page (auth/login).
 */
class MagicLinkController extends Controller
{
    /** Session key for the address a code was last sent to. */
    public const SESSION_EMAIL = 'sign_in.email';

    public function __construct(private readonly RateLimiter $limiter) {}

    /**
     * The old magic link page: the sign-in page has the form now.
     */
    public function create(): RedirectResponse
    {
        return redirect()->route('login', ['mode' => 'email']);
    }

    public function send(Request $request, EmailSignIn $signIn): RedirectResponse
    {
        $validated = $request->validate([
            'email' => ['required', 'string', 'email', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
        ]);

        $key = 'magic-link-send:'.$this->throttleKey($request);

        if ($this->limiter->tooManyAttempts($key, 5)) {
            return back()->withErrors(['email' => $this->throttleMessage($key)]);
        }

        $this->limiter->hit($key, 300);

        $signIn->send($validated['email'], $validated['name'] ?? null);

        $request->session()->put(self::SESSION_EMAIL, Str::lower($validated['email']));

        return redirect()->route('login', ['mode' => 'code'])
            ->with('status', __('If that address can sign in here, we have emailed it a code and a link.'));
    }

    /**
     * Confirmation page for an emailed link. A plain GET with no side
     * effects, so link scanners and prefetching cannot use up the link.
     */
    public function verify(Request $request): Response
    {
        $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string'],
        ]);

        return Inertia::render('auth/magic-confirm', [
            'email' => $request->string('email')->value(),
            'code' => $request->string('code')->value(),
        ]);
    }

    /**
     * Use a typed code or a confirmed link and sign in.
     */
    public function confirm(Request $request, EmailSignIn $signIn): RedirectResponse
    {
        $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string', 'max:100'],
            'remember' => ['nullable', 'boolean'],
        ]);

        $back = fn (string $message) => redirect()->route('login', ['mode' => $request->session()->has(self::SESSION_EMAIL) ? 'code' : 'email'])
            ->withErrors(['code' => $message]);

        $key = 'magic-link-login:'.$this->throttleKey($request);

        if ($this->limiter->tooManyAttempts($key, 10)) {
            return $back($this->throttleMessage($key));
        }

        $this->limiter->hit($key, 300);

        $user = $signIn->verify($request->string('email')->value(), $request->string('code')->value());

        if (! $user) {
            return $back(__('That code is wrong or has expired. Use the link in the latest email or ask for a new code.'));
        }

        $this->limiter->clear($key);
        $request->session()->forget(self::SESSION_EMAIL);

        if ($reason = Features::signInBlockedReason($user)) {
            return redirect()->route('login')->with('status', $reason);
        }

        return $this->signIn($request, $user);
    }

    /**
     * An emailed code proves the address, not the second factor: accounts
     * with two-factor authentication still answer the challenge.
     */
    private function signIn(Request $request, User $user): RedirectResponse
    {
        if (TwoFactorChallenge::required($user)) {
            return TwoFactorChallenge::start($user, remember: $request->boolean('remember'));
        }

        // A cookie that outlives the visit only for those who ask for it.
        Auth::login($user, $request->boolean('remember'));
        $request->session()->regenerate();

        return redirect()->intended(route('dashboard'));
    }

    private function throttleKey(Request $request): string
    {
        return Str::lower($request->input('email', '').'|'.$request->ip());
    }

    private function throttleMessage(string $key): string
    {
        $seconds = $this->limiter->availableIn($key);

        return __('auth.throttle', ['seconds' => $seconds, 'minutes' => ceil($seconds / 60)]);
    }
}
