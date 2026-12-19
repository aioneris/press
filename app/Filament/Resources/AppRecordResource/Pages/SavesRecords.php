<?php

namespace App\Filament\Resources\AppRecordResource\Pages;

use App\Filament\Content\EntryForm;
use App\Models\ContentCollection;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Between the record form and App\Services\Apps\Records.
 */
trait SavesRecords
{
    /**
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $previous
     * @return array{0: array<string, mixed>, 1: array<string, UploadedFile>}
     */
    private function toInput(ContentCollection $collection, array $data, array $previous): array
    {
        $values = app(EntryForm::class)->toInput($collection->getKey(), (array) ($data['values'] ?? []));
        $uploads = [];

        foreach ($collection->fields() as $field) {
            if (! in_array($field['type'], ['image', 'file'], true)) {
                continue;
            }

            $key = $field['key'];
            $values[$key] = ($data['removed'][$key] ?? false) ? null : ($previous[$key] ?? null);
            $upload = $data['uploads'][$key] ?? null;
            $upload = is_array($upload) ? reset($upload) : $upload;

            if ($upload instanceof UploadedFile) {
                $uploads[$key] = $upload;
            }
        }

        return [$values, $uploads];
    }

    private function forForm(ValidationException $e): ValidationException
    {
        $errors = [];

        foreach ($e->errors() as $key => $messages) {
            $name = str_starts_with($key, 'values.') ? substr($key, 7) : null;
            $isFile = $name !== null && in_array(array_column($this->collection()->fields(), 'type', 'key')[$name] ?? null, ['image', 'file'], true);
            $errors[$isFile ? "data.uploads.{$name}" : "data.{$key}"] = $messages;
        }

        return ValidationException::withMessages($errors);
    }

    private function actor(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
