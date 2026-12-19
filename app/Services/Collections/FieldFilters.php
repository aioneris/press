<?php

namespace App\Services\Collections;

use App\Enums\EntryFieldType;
use App\Models\AppRecordValue;
use App\Models\ContentCollection;
use App\Models\EntryValue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Filters, search words and sorting by field, the same for entries and
 * records. Takes checked field definitions and a fixed set of comparisons,
 * never SQL or column names from outside.
 */
class FieldFilters
{
    /**
     * Filters are ['is' => value] or ['min' => .., 'max' => ..], as people
     * type them. Anything that does not fit the field is ignored.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  class-string<EntryValue|AppRecordValue>  $values
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $filter
     */
    public function filter(Builder $query, string $values, string $foreignKey, ContentCollection $collection, array $field, array $filter): void
    {
        $type = EntryFieldType::from($field['type']);
        $column = $type->column();
        $conditions = [];

        foreach (['is' => '=', 'min' => '>=', 'max' => '<='] as $name => $operator) {
            $value = $this->comparable($field, $type, $filter[$name] ?? null, $name === 'max');

            if ($value !== null) {
                $conditions[] = [$column, $operator, $value];
            }
        }

        if ($conditions === []) {
            return;
        }

        $query->whereIn($query->getModel()->getQualifiedKeyName(), $values::query()->select($foreignKey)
            ->where('collection_id', $collection->getKey())
            ->where('field_key', $field['key'])
            ->where($conditions));
    }

    /**
     * Keep only what holds every one of these words.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  list<string>  $words
     */
    public function search(Builder $query, array $words): void
    {
        $column = $query->getModel()->qualifyColumn('search_text');

        foreach ($words as $word) {
            $query->whereRaw("{$column} LIKE ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $word).'%']);
        }
    }

    /**
     * Order by a field, with empty ones last whichever way it goes.
     *
     * @template T of Model
     *
     * @param  Builder<T>  $query
     * @param  array<string, mixed>  $field
     */
    public function sort(Builder $query, string $valuesTable, string $foreignKey, array $field, string $direction): void
    {
        $column = 'sorted.'.EntryFieldType::from($field['type'])->column();
        $model = $query->getModel();

        $query->select($model->getTable().'.*')
            ->leftJoin($valuesTable.' as sorted', fn ($join) => $join->on("sorted.{$foreignKey}", '=', $model->getQualifiedKeyName())->where('sorted.field_key', '=', $field['key']))
            ->orderByRaw("CASE WHEN {$column} IS NULL THEN 1 ELSE 0 END")
            ->orderBy($column, $direction === 'desc' ? 'desc' : 'asc');
    }

    /**
     * Sort choices for each sortable field, in both directions.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, string>
     */
    public function sorts(array $fields): array
    {
        $sorts = [];

        foreach ($fields as $key => $field) {
            if (! $field['sortable']) {
                continue;
            }

            [$up, $down] = match (EntryFieldType::from($field['type'])) {
                EntryFieldType::Text => [__('A to Z'), __('Z to A')],
                EntryFieldType::Date, EntryFieldType::DateTime => [__('earliest first'), __('latest first')],
                default => [__('low to high'), __('high to low')],
            };
            $sorts["{$key}:asc"] = "{$field['label']}, {$up}";
            $sorts["{$key}:desc"] = "{$field['label']}, {$down}";
        }

        return $sorts;
    }

    /**
     * What somebody typed as the stored value to compare with, or null when
     * it does not fit the field.
     *
     * @param  array<string, mixed>  $field
     */
    private function comparable(array $field, EntryFieldType $type, mixed $value, bool $upper): mixed
    {
        if (! is_scalar($value) || trim((string) $value) === '') {
            return null;
        }

        $value = trim((string) $value);

        return match ($type) {
            EntryFieldType::Choice => in_array($value, array_column($field['options'], 'value'), true) ? $value : null,
            EntryFieldType::Boolean => match ($value) {
                '1', 'yes', 'true' => 1,
                '0', 'no', 'false' => 0,
                default => null,
            },
            EntryFieldType::Number => is_numeric($value) ? $value + 0 : null,
            EntryFieldType::Money => EntryFields::toMinorUnits($value, (string) $field['currency']),
            EntryFieldType::Date => preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) ? $value.' 00:00:00' : null,
            EntryFieldType::DateTime => $this->dayEdge($value, $upper),
            default => null,
        };
    }

    /**
     * A day picked by a visitor, in the website's time zone, as the first
     * or last second of it in UTC.
     */
    private function dayEdge(string $day, bool $end): ?string
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}$/', $day)) {
            return null;
        }

        try {
            $date = Carbon::parse($day, EntryFields::timezone());
        } catch (Throwable) {
            return null;
        }

        return ($end ? $date->endOfDay() : $date->startOfDay())->utc()->format('Y-m-d H:i:s');
    }
}
