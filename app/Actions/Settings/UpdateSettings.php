<?php

namespace App\Actions\Settings;

use App\Models\Setting;
use Illuminate\Support\Arr;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Persists application settings state and uploaded assets.
 */
class UpdateSettings
{
    /**
     * @return list<string> the keys whose value changed
     */
    public function handle(array $state): array
    {
        $changed = [];

        foreach (Arr::dot($state) as $key => $value) {
            if ($key === 'site.logo' && blank($value)) {
                continue;
            }

            [$plain, $type] = $this->normalizeValue($value);

            if ((string) Setting::getValue($key, '') !== $plain) {
                $changed[] = $key;
            }

            Setting::updateOrCreate([
                'key' => $key,
            ], [
                'value' => $plain,
                'type' => $type,
                'group' => str($key)->before('.')->value(),
            ]);
        }

        return $changed;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function normalizeValue(mixed $value): array
    {
        if ($value instanceof TemporaryUploadedFile) {
            return [$value->storePublicly('logos', 'public'), 'string'];
        }

        if (is_array($value)) {
            $firstItem = reset($value);

            return $firstItem instanceof TemporaryUploadedFile
                ? [$firstItem->storePublicly('logos', 'public'), 'string']
                : ['', 'string'];
        }

        if (is_bool($value)) {
            return [$value ? 'true' : 'false', 'boolean'];
        }

        if (is_scalar($value)) {
            return [(string) $value, 'string'];
        }

        return ['', 'string'];
    }
}
