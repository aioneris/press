<?php

namespace App\Services\Apps;

use App\Enums\EntryFieldType;
use App\Models\AppRecord;
use App\Models\ContentCollection;
use App\Models\User;
use App\Services\Collections\EntryFields;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Number;

/**
 * Counts, sums, averages and extremes of records, for numbers and charts.
 * Starts from RecordQuery, so nobody's total ever holds a record they may
 * not see, or a field of it they may not see. Takes a fixed set of measures
 * and groups, never a formula. Answers are for one person: do not cache them.
 */
class RecordTotals
{
    public const MEASURES = ['count', 'sum', 'average', 'min', 'max'];

    public const PERIODS = ['today', 'week', 'month', 'year'];

    public const UNITS = ['day', 'week', 'month', 'year'];

    /** Bars a chart of dates can have. */
    public const MAX_STEPS = 60;

    /** Not field keys: those start with a letter. */
    public const STATUS = '_status';

    public const MADE = '_made';

    public function __construct(
        private readonly RecordQuery $query,
        private readonly AccessRules $access,
        private readonly EntryFields $fields,
    ) {}

    /**
     * One number, or null when what it is about is gone.
     *
     * @param  array{measure: string, field?: string|null, status?: string|null, date?: string|null, period?: string|null}  $ask
     * @param  array<string, mixed>  $within  Options of RecordQuery::build().
     * @return array{value: float|null, text: string}|null
     */
    public function number(ContentCollection $collection, ?User $viewer, array $ask, array $within = []): ?array
    {
        $field = $this->measured($collection, $ask);

        if ($field === false || ! $this->knowsStatus($collection, $ask['status'] ?? null)) {
            return null;
        }

        $query = $this->query->build($collection, $viewer, ['status' => $ask['status'] ?? null] + $within);

        if (filled($ask['period'] ?? null)) {
            $date = $this->dated($collection, $ask['date'] ?? self::MADE);

            if ($date === null) {
                return null;
            }

            $start = Carbon::now(EntryFields::timezone())->startOf($ask['period'] === 'today' ? 'day' : $ask['period'], ...self::monday($ask['period']));
            $column = $this->column($query, $viewer, $date, 'dated');
            $query->where($column, '>=', $this->moment($date, $start))
                ->where($column, '<', $this->moment($date, $start->copy()->add($ask['period'] === 'today' ? 'day' : $ask['period'], 1)));
        }

        $row = $this->aggregate($query, $viewer, $field)->toBase()->first();

        return $this->shown($ask['measure'], $field, self::merge($row === null ? [] : [(array) $row]));
    }

    /**
     * The same measure for each status, choice or stretch of time, with the
     * total over all of them. Null when what it is about is gone.
     *
     * @param  array{measure: string, field?: string|null, status?: string|null, group: string, unit: string, steps: int, direction: string}  $ask
     * @param  array<string, mixed>  $within
     * @return array{dates: bool, group_label: string, measure_label: string, currency: string|null, rows: list<array{label: string, short: string, value: float|null, text: string}>, total: array{label: string, value: float|null, text: string}, empty: bool}|null
     */
    public function groups(ContentCollection $collection, ?User $viewer, array $ask, array $within = []): ?array
    {
        $field = $this->measured($collection, $ask);
        $date = $this->dated($collection, $ask['group']);
        $by = $collection->publicFields()[$ask['group']] ?? null;

        if ($field === false || ! $this->knowsStatus($collection, $ask['status'] ?? null)) {
            return null;
        }

        $query = $this->query->build($collection, $viewer, ['status' => $ask['status'] ?? null] + $within);

        if ($date !== null) {
            $steps = $this->steps($ask);
            $column = $this->column($query, $viewer, $date, 'grouped');
            $edges = array_map(fn (Carbon $edge) => $this->moment($date, $edge), $steps);
            $query->where($column, '>=', $edges[0])->where($column, '<', $edges[count($edges) - 1]);
            $whens = implode(' ', array_map(fn (int $step) => "WHEN {$column} < ? THEN {$step}", range(0, count($edges) - 2)));
            $rows = $this->aggregate($query, $viewer, $field)->selectRaw("CASE {$whens} END AS bucket", array_slice($edges, 1));
            $labels = [];

            foreach (array_slice($steps, 0, -1) as $step => $start) {
                $labels[$step] = $this->stepLabels($start, $ask['unit']);
            }
        } elseif ($ask['group'] === self::STATUS && $collection->app()['statuses'] !== []) {
            $rows = $this->aggregate($query, $viewer, $field)->selectRaw('app_records.status AS bucket');
            $labels = array_column($collection->app()['statuses'], 'label', 'key');
        } elseif ($by !== null && in_array($by['type'], [EntryFieldType::Choice->value, EntryFieldType::Boolean->value], true)) {
            $column = $this->column($query, $viewer, $by, 'grouped');
            $rows = $this->aggregate($query, $viewer, $field)->selectRaw("{$column} AS bucket");
            $labels = $by['type'] === EntryFieldType::Boolean->value ? [1 => __('Yes'), 0 => __('No')] : array_column($by['options'], 'label', 'value');
        } else {
            return null;
        }

        $found = [];

        foreach ($rows->groupByRaw('bucket')->toBase()->get() as $row) {
            $key = $row->bucket === null ? '' : ($by !== null && $by['type'] === EntryFieldType::Boolean->value ? (int) $row->bucket : $row->bucket);
            // Nothing chosen, or a choice that is gone: still counted, or the total would be wrong.
            $found[isset($labels[$key]) ? $key : ''][] = (array) $row;
        }

        if (isset($found[''])) {
            $labels[''] = __('Not set');
        }

        $shown = [];

        foreach ($labels as $key => $label) {
            [$long, $short] = is_array($label) ? $label : [$label, $label];
            $shown[] = ['label' => $long, 'short' => $short] + $this->shown($ask['measure'], $field, self::merge($found[$key] ?? []));
        }

        $all = self::merge(array_merge(...array_values($found)));

        return [
            'dates' => $date !== null,
            'group_label' => match (true) {
                $date !== null => [__('Day'), __('Week'), __('Month'), __('Year')][(int) array_search($ask['unit'], self::UNITS, true)],
                $by !== null => $by['label'],
                default => __('Status'),
            },
            'measure_label' => $field === null ? $collection->name : $field['label'].', '.mb_strtolower(self::measures()[$ask['measure']]),
            'currency' => $field['currency'] ?? null,
            'rows' => $shown,
            'total' => ['label' => match ($ask['measure']) {
                'average' => __('Average of all'),
                'min' => __('Lowest of all'),
                'max' => __('Highest of all'),
                default => __('Total'),
            }] + $this->shown($ask['measure'], $field, $all),
            'empty' => ($field === null ? $all['items'] : $all['answered']) === 0,
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function measures(): array
    {
        return ['count' => __('How many'), 'sum' => __('Sum'), 'average' => __('Average'), 'min' => __('Lowest'), 'max' => __('Highest')];
    }

    /**
     * Fields that can be added up.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function numberFields(ContentCollection $collection): array
    {
        return self::ofType($collection, EntryFieldType::Number, EntryFieldType::Money);
    }

    /**
     * @return array<string, string>
     */
    public static function dateOptions(ContentCollection $collection): array
    {
        return [self::MADE => 'When it was made', ...array_column(self::ofType($collection, EntryFieldType::Date, EntryFieldType::DateTime), 'label', 'key')];
    }

    /**
     * What a chart of this collection can have a bar for.
     *
     * @return array<string, string>
     */
    public static function groupOptions(ContentCollection $collection): array
    {
        return [
            ...($collection->app()['statuses'] === [] ? [] : [self::STATUS => 'Status']),
            ...self::dateOptions($collection),
            ...array_column(self::ofType($collection, EntryFieldType::Choice, EntryFieldType::Boolean), 'label', 'key'),
        ];
    }

    // ---------------------------------------------------------------------

    /**
     * @return array<string, array<string, mixed>>
     */
    private static function ofType(ContentCollection $collection, EntryFieldType ...$types): array
    {
        return array_filter($collection->publicFields(), fn (array $field) => in_array(EntryFieldType::from($field['type']), $types, true));
    }

    /**
     * The field a measure is about: null for a count, false when it is gone.
     *
     * @param  array<string, mixed>  $ask
     * @return array<string, mixed>|false|null
     */
    private function measured(ContentCollection $collection, array $ask): array|false|null
    {
        return $ask['measure'] === 'count' ? null : (self::numberFields($collection)[$ask['field'] ?? ''] ?? false);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function dated(ContentCollection $collection, string $key): ?array
    {
        return $key === self::MADE
            ? ['key' => self::MADE, 'type' => EntryFieldType::DateTime->value, 'see' => []]
            : self::ofType($collection, EntryFieldType::Date, EntryFieldType::DateTime)[$key] ?? null;
    }

    private function knowsStatus(ContentCollection $collection, ?string $status): bool
    {
        return blank($status) || in_array($status, array_column($collection->app()['statuses'], 'key'), true);
    }

    /**
     * @param  Builder<AppRecord>  $query
     * @param  array<string, mixed>|null  $field
     * @return Builder<AppRecord>
     */
    private function aggregate(Builder $query, ?User $viewer, ?array $field): Builder
    {
        $query->selectRaw('COUNT(*) AS items');

        if ($field !== null) {
            $column = $this->column($query, $viewer, $field, 'measured');
            $query->selectRaw("COUNT({$column}) AS answered, SUM({$column}) AS added, MIN({$column}) AS lowest, MAX({$column}) AS highest");
        }

        return $query;
    }

    /**
     * Where a field's value can be read, joined as $as. A field some people
     * see only on some records leaves the other records out.
     *
     * @param  Builder<AppRecord>  $query
     * @param  array<string, mixed>  $field
     * @param  'dated'|'grouped'|'measured'  $as
     */
    private function column(Builder $query, ?User $viewer, array $field, string $as): string
    {
        if ($field['key'] === self::MADE) {
            return 'app_records.created_at';
        }

        if ($field['see'] !== [] && ! $this->access->staff($viewer, 'view')) {
            $this->access->matching($query, $field['see'], $viewer);
        }

        $query->leftJoin("app_record_values as {$as}", fn ($join) => $join->on("{$as}.record_id", '=', 'app_records.id')->where("{$as}.field_key", '=', $field['key']));

        return "{$as}.".EntryFieldType::from($field['type'])->column();
    }

    /**
     * Rows of groups as one, so a total is always made of the same numbers
     * as the bars above it.
     *
     * @param  list<array<string, mixed>>  $rows
     * @return array{items: int, answered: int, added: float, lowest: float|null, highest: float|null}
     */
    private static function merge(array $rows): array
    {
        $numbers = fn (string $key): array => array_map(floatval(...), array_filter(array_column($rows, $key), fn ($value) => $value !== null));
        $lowest = $numbers('lowest');
        $highest = $numbers('highest');

        return [
            'items' => (int) array_sum($numbers('items')),
            'answered' => (int) array_sum($numbers('answered')),
            'added' => (float) array_sum($numbers('added')),
            'lowest' => $lowest === [] ? null : min($lowest),
            'highest' => $highest === [] ? null : max($highest),
        ];
    }

    /**
     * A measure as a number to draw and as text to read. Both are rounded
     * the same way.
     *
     * @param  array<string, mixed>|null  $field
     * @param  array{items: int, answered: int, added: float, lowest: float|null, highest: float|null}  $row
     * @return array{value: float|null, text: string}
     */
    private function shown(string $measure, ?array $field, array $row): array
    {
        $value = match ($measure) {
            'sum' => $row['added'],
            'average' => $row['answered'] === 0 ? null : $row['added'] / $row['answered'],
            'min' => $row['lowest'],
            'max' => $row['highest'],
            default => (float) $row['items'],
        };

        if ($value === null) {
            return ['value' => null, 'text' => '–'];
        }

        if ($field !== null && $field['type'] === EntryFieldType::Money->value) {
            $minor = (int) round($value);

            return ['value' => (float) EntryFields::toMajorUnits($minor, (string) $field['currency']), 'text' => (string) $this->fields->text($field, $minor)];
        }

        $digits = $measure === 'average' ? 2 : 6;
        $value = round($value, $digits);

        return ['value' => $value, 'text' => Number::format($value, maxPrecision: $digits, locale: app()->getLocale()) ?: (string) $value];
    }

    /**
     * Where each step of a chart of dates begins, in the website's time
     * zone, and where the last one ends.
     *
     * @param  array<string, mixed>  $ask
     * @return non-empty-list<Carbon>
     */
    private function steps(array $ask): array
    {
        $count = max(1, min(self::MAX_STEPS, (int) $ask['steps']));
        $first = Carbon::now(EntryFields::timezone())->startOf($ask['unit'], ...self::monday($ask['unit']));

        if ($ask['direction'] === 'past') {
            $first->sub($ask['unit'], $count - 1);
        }

        return array_map(fn (int $step) => $first->copy()->add($ask['unit'], $step), range(0, $count));
    }

    /**
     * @return list<int>
     */
    private static function monday(string $unit): array
    {
        return $unit === 'week' ? [Carbon::MONDAY] : [];
    }

    /**
     * A moment as the column holds it: whole days have no time zone, and
     * everything else is in UTC.
     *
     * @param  array<string, mixed>  $field
     */
    private function moment(array $field, Carbon $edge): string
    {
        return $field['type'] === EntryFieldType::Date->value ? $edge->format('Y-m-d 00:00:00') : $edge->copy()->utc()->format('Y-m-d H:i:s');
    }

    /**
     * @return array{string, string}
     */
    private function stepLabels(Carbon $start, string $unit): array
    {
        $start = $start->copy()->locale(app()->getLocale());

        return match ($unit) {
            'day' => [$start->isoFormat('ll'), $start->isoFormat('D MMM')],
            'week' => [__('Week of :date', ['date' => $start->isoFormat('ll')]), $start->isoFormat('D MMM')],
            'month' => [$start->isoFormat('MMMM YYYY'), $start->isoFormat('MMM YYYY')],
            default => [$start->isoFormat('YYYY'), $start->isoFormat('YYYY')],
        };
    }
}
