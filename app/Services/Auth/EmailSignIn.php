<?php

namespace App\Services\Auth;

use App\Models\MagicLink;
use App\Models\User;
use App\Notifications\SignInCode;
use App\Support\Features;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Throwable;

/**
 * Passwordless sign-in and sign-up by email: one email carries a 6-digit
 * code to type in and a link to click; either works once.
 *
 * Nothing here tells the visitor whether an address has an account: the
 * same answer is given whether or not an email was sent.
 */
final class EmailSignIn
{
    public const MINUTES = 15;

    /** Wrong codes allowed before the code stops working. */
    public const MAX_ATTEMPTS = 5;

    /**
     * Wrong codes an address may collect in a day, from anywhere and over any
     * number of emails. After that only the emailed link works, which cannot
     * be guessed, so nobody can lock the owner out.
     */
    public const MAX_DAILY_GUESSES = 20;

    /**
     * Email a code to an existing account, or, while registration is
     * open, to a new address: the code creates its account. Without a
     * name, the account is named after the start of the address.
     */
    public function send(string $email, ?string $name = null): void
    {
        $email = Str::lower(trim($email));
        $user = User::query()->where('email', $email)->first();

        if (! $user && ! Features::enabled(Features::REGISTRATION)) {
            return;
        }

        $code = str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        $token = Str::random(40);

        DB::transaction(function () use ($email, $user, $name, $code, $token): void {
            // Only the newest email works.
            MagicLink::query()->where('email', $email)->whereNull('used_at')->delete();

            MagicLink::create([
                'user_id' => $user?->getKey(),
                'email' => $email,
                'name' => $user ? null : Str::limit(trim((string) $name), 255, ''),
                'code' => Hash::make($token),
                'otp' => Hash::make($code),
                'expires_at' => now()->addMinutes(self::MINUTES),
            ]);
        });

        try {
            Notification::route('mail', $email)->notify(new SignInCode(
                $code,
                route('magic.verify', ['email' => $email, 'code' => $token]),
                newAccount: $user === null,
            ));
        } catch (Throwable $e) {
            Log::error('A sign-in code email could not be sent.', ['error' => $e->getMessage()]);
        }
    }

    /**
     * The account for a valid code (6 digits) or link token, creating it
     * for a pending sign-up. Null when the code is wrong, used or expired.
     */
    public function verify(string $email, string $code): ?User
    {
        $email = Str::lower(trim($email));
        $code = trim($code);

        $link = MagicLink::query()
            ->where('email', $email)
            ->whereNull('used_at')
            ->where('expires_at', '>', now())
            ->latest('id')
            ->first();

        if (! $link || ! $this->matches($link, $code)) {
            return null;
        }

        return DB::transaction(function () use ($link, $email): ?User {
            // Claim the link; a second request with the same code finds it used.
            $claimed = MagicLink::query()->whereKey($link->getKey())->whereNull('used_at')->update(['used_at' => now()]);

            if ($claimed === 0) {
                return null;
            }

            $user = $link->user ?? User::query()->where('email', $email)->first() ?? $this->register($email, (string) $link->name);

            if ($user && $user->email_verified_at === null) {
                // Until now nobody had shown they own this address, so whoever
                // made the account may not: their password must not keep working.
                $user->forceFill(['password' => Hash::make(Str::random(40)), 'remember_token' => Str::random(60)])->save();
                $user->markEmailAsVerified();
            }

            RateLimiter::clear(self::guessKey($email));

            return $user;
        });
    }

    private function matches(MagicLink $link, string $code): bool
    {
        if (! preg_match('/^\d{6}$/', $code)) {
            return Hash::check($code, $link->code);
        }

        // Counted before comparing, so parallel guesses cannot share a try.
        $counted = MagicLink::query()->whereKey($link->getKey())->where('attempts', '<', self::MAX_ATTEMPTS)->increment('attempts');

        return $link->otp !== null
            && $counted === 1
            && RateLimiter::hit(self::guessKey((string) $link->email), 86400) <= self::MAX_DAILY_GUESSES
            && Hash::check($code, $link->otp);
    }

    private static function guessKey(string $email): string
    {
        return 'sign-in-code-guesses:'.$email;
    }

    /**
     * A sign-up confirmed by its code. Registration may have closed since
     * the code was sent.
     */
    private function register(string $email, string $name): ?User
    {
        if (! Features::enabled(Features::REGISTRATION)) {
            return null;
        }

        $user = new User;
        $user->forceFill([
            'name' => $name !== '' ? $name : Str::before($email, '@'),
            'email' => $email,
            'password' => Hash::make(Str::random(40)),
            'email_verified_at' => now(),
            'waitlisted_at' => Features::registrationNeedsApproval() ? now() : null,
        ])->save();

        event(new Registered($user));

        return $user;
    }
}
