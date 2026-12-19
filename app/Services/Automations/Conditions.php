<?php

namespace App\Services\Automations;

use App\Models\AppRecord;
use App\Models\Entry;
use App\Services\Collections\EntryFields;

/**
 * Whether an item is as an automation wants it. All conditions must hold;
 * one about a field that is gone never does.
 */
class Conditions
{
    public function __construct(private readonly EntryFields $fields) {}

    /**
     * @param  list<array<string, mixed>>  $conditions
     */
    public function hold(array $conditions, AppRecord|Entry $item): bool
    {
        if ($conditions === []) {
            return true;
        }

        $fields = array_column($item->collection->fields(), null, 'key');
        $values = $this->fields->resolve(array_values($fields), $item instanceof AppRecord ? $item->values : (array) ($item->publishedVersion ?? $item->draftVersion)?->get('values', []));

        foreach ($conditions as ['field' => $key, 'op' => $op, 'value' => $wanted]) {
            if ($key === '@status') {
                $value = $item instanceof AppRecord ? $item->status : null;
            } elseif (isset($fields[$key])) {
                $value = $values[$key];
            } else {
                return false;
            }

            $holds = match ($op) {
                'is' => $this->same($value, $wanted),
                'is_not' => ! $this->same($value, $wanted),
                'more' => $value !== null && $value > $wanted,
                'less' => $value !== null && $value < $wanted,
                'filled' => $value !== null && $value !== [],
                'empty' => $value === null || $value === [],
                default => false,
            };

            if (! $holds) {
                return false;
            }
        }

        return true;
    }

    private function same(mixed $value, mixed $wanted): bool
    {
        return is_string($value) && is_string($wanted)
            ? mb_strtolower(trim($value)) === mb_strtolower(trim($wanted))
            : $value === $wanted || (is_numeric($value) && is_numeric($wanted) && (float) $value === (float) $wanted);
    }
}
