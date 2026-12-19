<?php

namespace App\Services\Apps;

use App\Enums\EntryFieldType;
use App\Models\AppFile;
use App\Models\ContentCollection;
use App\Models\User;
use App\Services\Collections\EntryFields;
use App\Services\Website\PublicMedia;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Collection fields as controls of a form on the website, and what comes
 * back from that form as values to store. Checking the values is the
 * services' job; anything that does not fit is passed on for them to refuse.
 */
class MemberFields
{
    public function __construct(
        private readonly Relationships $relationships,
        private readonly PublicMedia $media,
    ) {}

    /**
     * What every entry has besides its own fields, in the same shape.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function builtIn(ContentCollection $collection): array
    {
        $field = fn (string $key, string $label, EntryFieldType $type, bool $required = false): array => [
            'key' => $key, 'label' => $label, 'type' => $type->value, 'help' => null, 'required' => $required, 'public' => true,
            'options' => [], 'currency' => null, 'default' => null, 'target' => null, 'max' => null, 'on_delete' => null, 'see' => [], 'change' => [],
        ];

        return [
            'title' => $field('title', __('Title'), EntryFieldType::Text, true),
            'summary' => $field('summary', __('Summary'), EntryFieldType::Text),
            'image' => $field('image', __('Picture'), EntryFieldType::Image),
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values  As stored.
     * @param  bool  $records  Files belong to a record, not to the media library.
     * @return list<array<string, mixed>>
     */
    public function controls(array $fields, array $values, ?User $viewer, bool $records): array
    {
        return array_values(array_map(function (array $field) use ($values, $viewer, $records): array {
            $type = EntryFieldType::from($field['type']);
            $value = $values[$field['key']] ?? $field['default'];
            $options = match ($type) {
                EntryFieldType::Choice => $field['options'],
                EntryFieldType::Relationship => $this->choices($field, $viewer, (array) $value),
                default => [],
            };

            return [
                'key' => $field['key'],
                'label' => $field['label'].($type === EntryFieldType::Money ? " ({$field['currency']})" : ''),
                'type' => $type->value,
                'help' => $field['help'],
                'required' => $field['required'] && $type !== EntryFieldType::Boolean,
                'options' => $options,
                'multiple' => $type === EntryFieldType::Relationship && $field['max'] > 1,
                'value' => $this->toForm($field, $type, $value),
                'file' => $type->isMedia() && is_int($value) ? $this->file($value, $records) : null,
            ];
        }, $fields));
    }

    /**
     * Values for the fields a form offered. One that was left out of the
     * request counts as empty, so a required field cannot be skipped.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $input
     * @param  list<string>  $removed  File fields to empty.
     * @param  array<string, mixed>  $previous
     * @return array<string, mixed>
     */
    public function values(array $fields, array $input, array $removed, array $previous): array
    {
        $values = [];

        foreach ($fields as $key => $field) {
            $type = EntryFieldType::from($field['type']);
            $value = $input[$key] ?? null;
            $value = is_string($value) && trim($value) === '' ? null : $value;

            $values[$key] = match (true) {
                $type->isMedia() => in_array($key, $removed, true) ? null : ($previous[$key] ?? null),
                $value === null => null,
                $type === EntryFieldType::RichText => is_string($value) ? PlainRichText::merge(mb_substr($value, 0, 50000), is_array($previous[$key] ?? null) ? $previous[$key] : null) : $value,
                $type === EntryFieldType::Number => is_numeric($value) ? $value + 0 : $value,
                $type === EntryFieldType::Money => is_scalar($value) ? (EntryFields::toMinorUnits($value, (string) $field['currency']) ?? $value) : $value,
                $type === EntryFieldType::Boolean => in_array($value, [true, 1, '1', 'true', 'on'], true),
                $type === EntryFieldType::DateTime => $this->utc($value),
                $type === EntryFieldType::Relationship => array_values(array_unique(array_map(fn ($id) => is_numeric($id) ? (int) $id : $id, array_filter((array) $value, fn ($id) => $id !== '' && $id !== null)), SORT_REGULAR)),
                default => $value,
            };
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function toForm(array $field, EntryFieldType $type, mixed $value): mixed
    {
        return match ($type) {
            EntryFieldType::Boolean => (bool) $value,
            EntryFieldType::Relationship => array_map(strval(...), array_values((array) $value)),
            EntryFieldType::RichText => PlainRichText::fromDocument(is_array($value) ? $value : null),
            EntryFieldType::Image, EntryFieldType::File => null,
            EntryFieldType::Money => $value === null ? '' : EntryFields::toMajorUnits((int) $value, (string) $field['currency']),
            EntryFieldType::DateTime => $value === null ? '' : Carbon::parse($value, 'UTC')->timezone(EntryFields::timezone())->format('Y-m-d\TH:i'),
            default => (string) $value,
        };
    }

    private function utc(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value;
        }

        try {
            return Carbon::parse($value, EntryFields::timezone())->utc()->format('Y-m-d\TH:i:s\Z');
        } catch (Throwable) {
            return $value;
        }
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  array<array-key, mixed>  $chosen
     * @return list<array{value: string, label: string}>
     */
    private function choices(array $field, ?User $viewer, array $chosen): array
    {
        $choices = $this->relationships->choices($field, $viewer);

        // What is linked already stays a choice, even when the person can no longer see what it is.
        foreach (array_diff($chosen, array_keys($choices)) as $id) {
            $choices[$id] = $this->relationships->visible($field, [$id], $viewer)[0]['label'];
        }

        return array_map(fn (int $id, string $label) => ['value' => (string) $id, 'label' => $label], array_keys($choices), $choices);
    }

    /**
     * @return array{name: string, url: string|null}|null
     */
    private function file(int $id, bool $record): ?array
    {
        if ($record) {
            $file = AppFile::query()->find($id);

            return $file === null ? null : ['name' => $file->filename, 'url' => $file->url()];
        }

        $file = $this->media->file($id, waiting: true);

        return $file === null ? null : ['name' => $file['name'], 'url' => $file['url']];
    }
}
