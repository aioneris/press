<?php

namespace App\Filament\Resources\ContentCollectionResource\Pages;

use Illuminate\Validation\ValidationException;

/**
 * Points errors from the collections service at form fields: the service
 * numbers fields and choices, the form keys them by item.
 */
final class CollectionErrors
{
    /**
     * @param  array<array-key, mixed>  $state  The form's "fields" state.
     */
    public static function forForm(ValidationException $e, array $state): ValidationException
    {
        $items = array_keys($state);
        $errors = [];

        foreach ($e->errors() as $key => $messages) {
            $parts = explode('.', $key);

            if ($parts[0] === 'fields' && isset($parts[1], $items[(int) $parts[1]])) {
                $item = $items[(int) $parts[1]];
                $parts[1] = (string) $item;

                if (($parts[2] ?? null) === 'options' && isset($parts[3])) {
                    $parts[3] = (string) (array_keys((array) ($state[$item]['options'] ?? []))[(int) $parts[3]] ?? $parts[3]);
                }

                // Shown where the person can act on it: keys and the list of choices have no input of their own.
                if (in_array($parts[2] ?? null, ['key', 'options'], true) && ! isset($parts[3])) {
                    $parts[2] = 'label';
                }
            }

            $errors['data.'.implode('.', $parts)] = $messages;
        }

        return ValidationException::withMessages($errors);
    }
}
