<?php

namespace App\Services\Apps;

use App\Models\User;
use App\Services\Forms\Captcha;
use App\Services\Forms\FormSubmitter;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * What a form on the website was made for, sealed so it cannot be changed
 * in the browser: the collection, the fields it asked for, links filled in
 * for the person, and the version being edited. It grants nothing; access
 * rules are checked again when the form comes back.
 */
class FormTokens
{
    private const HOURS = 24;

    /** Seconds a person needs at least to fill in a form. Asked of guests only. */
    private const MIN_SECONDS = 2;

    public function __construct(private readonly Captcha $captcha) {}

    /**
     * @param  array{collection: string, item?: int|null, lock?: int, fields: list<string>, presets?: array<string, list<int>>, block?: string|null, message?: string|null, next?: string|null}  $form
     */
    public function seal(array $form, ?User $viewer): string
    {
        return Crypt::encryptString((string) json_encode($form + [
            'item' => null, 'lock' => 0, 'presets' => [], 'block' => null, 'message' => null, 'next' => null,
            'user' => $viewer?->getKey(), 'nonce' => Str::random(20), 'time' => now()->getTimestamp(),
        ]));
    }

    /**
     * @return array{collection: string, item: int|null, lock: int, fields: list<string>, presets: array<string, list<int>>, block: string|null, message: string|null, next: string|null, user: int|null, nonce: string, time: int}
     *
     * @throws ValidationException
     */
    public function open(mixed $token): array
    {
        try {
            $form = json_decode(Crypt::decryptString(is_string($token) ? $token : ''), true, 8, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            $form = null;
        }

        if (! is_array($form) || ! isset($form['collection'], $form['fields'], $form['nonce'], $form['time']) || now()->getTimestamp() - $form['time'] > self::HOURS * 3600) {
            throw ValidationException::withMessages(['form' => __('This form is out of date. Reload the page and try again.')]);
        }

        return $form;
    }

    /**
     * Whether a guest's submission looks like a bot's.
     *
     * @param  array<string, mixed>  $form
     */
    public function spam(array $form, Request $request): bool
    {
        return filled($request->input(FormSubmitter::HONEYPOT)) || now()->getTimestamp() - (int) $form['time'] < self::MIN_SECONDS;
    }

    /**
     * @throws ValidationException
     */
    public function checkCaptcha(Request $request): void
    {
        if ($this->captcha->enabled() && ! $this->captcha->verify($request->string('captcha')->value())) {
            throw ValidationException::withMessages(['captcha' => __('Please confirm you are not a robot, then send the form again.')]);
        }
    }

    /**
     * Run something once for a form, so a double click never sends it
     * twice: the second waits for the first and does nothing when that
     * worked. A failed try can be repeated. Something else sent with a form
     * that was used already, such as after going back, is refused.
     *
     * @param  array<string, mixed>  $form
     * @param  callable(): mixed  $send
     *
     * @throws ValidationException
     */
    public function once(array $form, Request $request, callable $send): void
    {
        $key = 'app-form:'.$form['nonce'];
        $sent = hash('sha256', (string) json_encode([
            $request->input('values'), $request->input('removed'),
            array_map(fn (UploadedFile $file) => [$file->getClientOriginalName(), hash_file('sha256', $file->getRealPath())], array_filter(Arr::dot((array) $request->file('values')), fn ($file) => $file instanceof UploadedFile && $file->isValid())),
        ]));

        try {
            Cache::lock($key.':lock', 60)->block(20, function () use ($key, $sent, $send): void {
                $before = Cache::get($key);

                if ($before === null) {
                    $send();
                    Cache::put($key, $sent, now()->addHours(self::HOURS + 1));
                } elseif ($before !== $sent) {
                    throw ValidationException::withMessages(['form' => __('This form was sent already. Reload the page to send another.')]);
                }
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages(['form' => __('This form is still being sent. Wait a moment and look whether it arrived.')]);
        }
    }
}
