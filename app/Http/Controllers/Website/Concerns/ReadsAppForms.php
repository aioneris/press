<?php

namespace App\Http\Controllers\Website\Concerns;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/**
 * What a form of the website's app sends (resources/js/website/app-form.tsx).
 */
trait ReadsAppForms
{
    /**
     * @return array<string, mixed>
     */
    private function input(Request $request): array
    {
        $values = $request->input('values');

        return is_array($values) ? $values : [];
    }

    /**
     * @return list<string>
     */
    private function removed(Request $request): array
    {
        return array_values(array_filter((array) $request->input('removed'), is_string(...)));
    }

    /**
     * @param  array<string, array<string, mixed>>  $asked
     * @return array<string, UploadedFile>
     */
    private function uploads(Request $request, array $asked): array
    {
        $uploads = [];

        foreach ($asked as $key => $field) {
            $file = in_array($field['type'], ['image', 'file'], true) ? $request->file("values.{$key}") : null;

            if ($file instanceof UploadedFile) {
                $uploads[$key] = $file;
            }
        }

        return $uploads;
    }

    private function askToSignIn(): RedirectResponse
    {
        return redirect()->guest(route('login'))->with('status', __('You were signed out. Sign in to continue.'));
    }
}
