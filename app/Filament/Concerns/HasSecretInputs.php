<?php

namespace App\Filament\Concerns;

use App\Models\Setting;
use Filament\Forms\Components\TextInput;

/**
 * Fields for saved keys and passwords: they say whether one is saved, and
 * the page never sends it to the browser.
 */
trait HasSecretInputs
{
    private static function isSaved(string $key): bool
    {
        return filled(Setting::getValue($key));
    }

    private static function secretInput(string $key, ?string $example = null): TextInput
    {
        return TextInput::make($key)
            ->password()
            ->revealable()
            // Browsers must not fill in the admin's own password.
            ->autocomplete('new-password')
            ->placeholder(fn () => self::isSaved($key) ? 'Saved. Type to replace.' : $example);
    }
}
