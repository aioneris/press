<?php

namespace App\Services\Automations;

use App\Enums\EntryFieldType;
use App\Models\AppRecord;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\Page;
use App\Models\User;
use App\Services\Collections\EntryFields;
use App\Services\Collections\Placeholders;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * What an automation may be made of: one trigger, conditions that must all
 * hold, and a short list of actions, each from a fixed list. No formulas,
 * no loops, no addresses typed in: people are the owner, the owner of
 * something linked, or staff chosen by name.
 *
 * Values are kept as the fields store them. Anything unknown is refused.
 */
class Definition
{
    public const CREATED = 'created';

    public const STATUS_CHANGED = 'status_changed';

    public const PUBLISHED = 'published';

    public const DATE = 'date';

    public const MAX_ACTIONS = 10;

    public const MAX_CONDITIONS = 10;

    public const MAX_STAFF = 20;

    public const ACTIONS = ['email', 'notify', 'status', 'set_field', 'create'];

    public const UNITS = ['minutes' => 1, 'hours' => 60, 'days' => 1440];

    /** A year, in minutes. */
    private const MAX_OFFSET = 527040;

    /** The moment a record was made, as a date to count from. */
    public const MADE = 'created_at';

    /** Words in messages besides the collection's own fields. A field with the same key goes first. */
    public const WORDS = ['title' => 'What it is called', 'item_status' => 'Its status', 'recipient_name' => 'Who the message goes to', 'site_name' => 'Your website'];

    public function __construct(private readonly EntryFields $fields) {}

    /**
     * Check a definition and return it complete.
     *
     * @param  array<string, mixed>  $input
     * @return array{trigger: array<string, mixed>, conditions: list<array<string, mixed>>, actions: list<array<string, mixed>>}
     *
     * @throws ValidationException
     */
    public function check(ContentCollection $collection, array $input): array
    {
        $fields = array_column($collection->fields(), null, 'key');
        $statuses = array_column($collection->app()['statuses'], 'key');
        $recipients = fn () => ['required', 'array', 'list', 'min:1'];

        $validated = Validator::make($input, [
            'trigger' => ['required', 'array:type,from,to,again,field,amount,unit,when,at'],
            'trigger.type' => ['required', Rule::in(array_keys(self::triggers($collection)))],
            'trigger.from' => ['nullable', 'array', 'list'],
            'trigger.from.*' => ['string', Rule::in($statuses)],
            'trigger.to' => ['nullable', 'array', 'list'],
            'trigger.to.*' => ['string', Rule::in($statuses)],
            'trigger.again' => ['nullable', 'boolean'],
            'trigger.field' => ['nullable', 'required_if:trigger.type,date', Rule::in(array_keys(self::dates($collection)))],
            'trigger.amount' => ['nullable', 'integer', 'min:0'],
            'trigger.unit' => ['nullable', 'required_if:trigger.type,date', Rule::in(array_keys(self::UNITS))],
            'trigger.when' => ['nullable', 'required_if:trigger.type,date', Rule::in(['before', 'after'])],
            'trigger.at' => ['nullable', 'string', 'date_format:H:i'],
            'conditions' => ['nullable', 'array', 'list', 'max:'.self::MAX_CONDITIONS],
            'conditions.*' => ['array:field,op,value'],
            'conditions.*.field' => ['required', 'string', Rule::in(array_keys(self::conditionFields($collection)))],
            'conditions.*.op' => ['required', 'string'],
            'actions' => ['required', 'array', 'list', 'min:1', 'max:'.self::MAX_ACTIONS],
            'actions.*' => ['array'],
            'actions.*.type' => ['required', 'string', Rule::in($collection->holdsRecords() ? self::ACTIONS : ['email', 'notify', 'create'])],
        ], ['in' => 'This is no longer here. Choose again.', 'actions.required' => 'Add at least one thing to do.'], [
            'trigger.type' => 'when it runs', 'trigger.field' => 'date', 'trigger.amount' => 'how long', 'conditions.*.field' => 'field', 'conditions.*.op' => 'comparison',
        ])->validate();

        $errors = [];
        $conditions = [];

        foreach ($validated['conditions'] ?? [] as $index => $condition) {
            try {
                $conditions[] = $this->condition($collection, $fields, $condition + ['value' => $input['conditions'][$index]['value'] ?? null]);
            } catch (ValidationException $e) {
                $errors += $this->under("conditions.{$index}", $e);
            }
        }

        $actions = [];

        foreach (array_values((array) $input['actions']) as $index => $action) {
            try {
                $type = $action['type'];
                $rules = match ($type) {
                    'email' => ['to' => $recipients(), 'subject' => ['required', 'string', 'max:150'], 'message' => ['required', 'string', 'max:5000'], 'page_id' => ['nullable', 'integer']],
                    'notify' => ['to' => $recipients(), 'message' => ['required', 'string', 'max:300'], 'page_id' => ['nullable', 'integer']],
                    'status' => ['status' => ['required', 'string', Rule::in($statuses)]],
                    'set_field' => ['field' => ['required', 'string', Rule::in(array_keys(self::settable($fields)))], 'value' => ['nullable']],
                    default => ['collection' => ['required', 'string'], 'owner' => ['required', Rule::in(['same', 'nobody'])], 'values' => ['nullable', 'array', 'list', 'max:'.EntryFields::MAX_FIELDS]],
                };

                if ($unknown = array_diff(array_keys($action), ['type', ...array_keys($rules)])) {
                    throw ValidationException::withMessages(['type' => 'Unknown setting ['.implode(', ', $unknown).'].']);
                }

                $action = ['type' => $type] + Validator::make($action, $rules, ['in' => 'This is no longer here. Choose again.', 'to.required' => 'Choose who gets it.'], ['page_id' => 'page'])->validate();
                $actions[] = match ($type) {
                    'email', 'notify' => $this->message($collection, $fields, $action),
                    'set_field' => ['type' => $type, 'field' => $action['field'], 'value' => $this->value($fields[$action['field']], $action['value'] ?? null)],
                    'create' => $this->create($collection, $fields, $action),
                    default => $action,
                };
            } catch (ValidationException $e) {
                $errors += $this->under("actions.{$index}", $e);
            }
        }

        $trigger = $this->trigger($collection, $validated['trigger'], $errors);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['trigger' => $trigger, 'conditions' => $conditions, 'actions' => $actions];
    }

    // ---------------------------------------------------------------------
    // What there is to choose from
    // ---------------------------------------------------------------------

    /**
     * @return array<string, string>
     */
    public static function triggers(ContentCollection $collection): array
    {
        $one = mb_strtolower($collection->singular);

        if (! $collection->holdsRecords()) {
            return [self::CREATED => "A member sends in a new {$one}", self::PUBLISHED => "A {$one} is published"];
        }

        return [
            self::CREATED => "A new {$one} is made",
            ...($collection->app()['statuses'] === [] ? [] : [self::STATUS_CHANGED => 'Its status changes']),
            self::DATE => 'Some time before or after a date',
        ];
    }

    /**
     * Dates to count from.
     *
     * @return array<string, string>
     */
    public static function dates(ContentCollection $collection): array
    {
        if (! $collection->holdsRecords()) {
            return [];
        }

        $dates = [self::MADE => 'The day it was made'];

        foreach ($collection->fields() as $field) {
            if (in_array($field['type'], ['date', 'datetime'], true)) {
                $dates[$field['key']] = $field['label'];
            }
        }

        return $dates;
    }

    /**
     * Whether a date has no time of its own, so the automation says when on the day.
     */
    public static function isWholeDay(ContentCollection $collection, ?string $field): bool
    {
        return (array_column($collection->fields(), 'type', 'key')[$field ?? ''] ?? null) === EntryFieldType::Date->value;
    }

    /**
     * @return array<string, string>
     */
    public static function conditionFields(ContentCollection $collection): array
    {
        return [
            ...($collection->app()['statuses'] === [] ? [] : ['@status' => 'Status']),
            ...array_column($collection->fields(), 'label', 'key'),
        ];
    }

    /**
     * Ways to compare a field.
     *
     * @return array<string, string>
     */
    public static function operators(ContentCollection $collection, ?string $field): array
    {
        $is = ['is' => 'is', 'is_not' => 'is not'];
        $filled = ['filled' => 'is filled in', 'empty' => 'is empty'];

        if ($field === '@status') {
            return $is;
        }

        return match (array_column($collection->fields(), 'type', 'key')[$field ?? ''] ?? null) {
            null => [],
            'text', 'email', 'url', 'choice' => $is + $filled,
            'number', 'money' => ['is' => 'is', 'more' => 'is more than', 'less' => 'is less than'] + $filled,
            'boolean' => ['is' => 'is'],
            default => $filled,
        };
    }

    public static function needsValue(?string $operator): bool
    {
        return in_array($operator, ['is', 'is_not', 'more', 'less'], true);
    }

    /**
     * Fields an action can fill in with something fixed.
     *
     * @param  array<string, array<string, mixed>>  $fields
     * @return array<string, array<string, mixed>>
     */
    public static function settable(array $fields): array
    {
        return array_filter($fields, fn (array $field) => in_array($field['type'], ['text', 'email', 'url', 'number', 'money', 'boolean', 'choice', 'date', 'datetime'], true));
    }

    /**
     * People a message can go to.
     *
     * @return array<string, string>
     */
    public static function recipients(ContentCollection $collection): array
    {
        $people = ['owner' => $collection->holdsRecords() ? 'The member it belongs to' : 'The member who sent it in'];

        foreach ($collection->fields() as $field) {
            if ($field['type'] === EntryFieldType::Relationship->value) {
                $people["linked:{$field['key']}"] = "The owner of the linked “{$field['label']}”";
            }
        }

        return $people;
    }

    /**
     * Staff who may see what is in the collection.
     *
     * @return array<string, string>
     */
    public static function staff(ContentCollection $collection): array
    {
        return User::query()->whereHas('roles', fn ($query) => $query->where('name', '!=', 'user'))->orderBy('name')->limit(200)->get()
            ->filter(fn (User $user) => self::isStaffFor($user, $collection))
            ->mapWithKeys(fn (User $user) => ["staff:{$user->getKey()}" => "{$user->name} ({$user->email})"])->all();
    }

    public static function isStaffFor(User $user, ContentCollection $collection): bool
    {
        return $user->canAccessPanel(Filament::getPanel('admin')) && Gate::forUser($user)->allows('viewAny', $collection->holdsRecords() ? AppRecord::class : Entry::class);
    }

    /**
     * What a field of a new record can be filled with besides something
     * fixed: fields of the same kind, and for a link the item itself.
     *
     * @param  array<string, mixed>  $target
     * @return array<string, string>
     */
    public static function sources(ContentCollection $from, array $target): array
    {
        $sources = $target['type'] === EntryFieldType::Relationship->value && $target['target'] === $from->key ? ['@item' => "This {$from->singular}"] : [];

        if ($target['type'] === EntryFieldType::Text->value) {
            $sources['@title'] = 'What it is called';
        }

        foreach (in_array($target['type'], ['image', 'file'], true) ? [] : $from->fields() as $field) {
            if (EntryFields::typeKey($field) === EntryFields::typeKey($target) && $field['currency'] === $target['currency']) {
                $sources[$field['key']] = $field['label'];
            }
        }

        return $sources;
    }

    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $trigger
     * @param  array<string, list<string>>  $errors
     * @return array<string, mixed>
     */
    private function trigger(ContentCollection $collection, array $trigger, array &$errors): array
    {
        if ($trigger['type'] === self::STATUS_CHANGED) {
            return ['type' => self::STATUS_CHANGED, 'from' => array_values($trigger['from'] ?? []), 'to' => array_values($trigger['to'] ?? [])];
        }

        if ($trigger['type'] === self::PUBLISHED) {
            return ['type' => self::PUBLISHED, 'again' => (bool) ($trigger['again'] ?? false)];
        }

        if ($trigger['type'] !== self::DATE) {
            return ['type' => $trigger['type']];
        }

        $day = self::isWholeDay($collection, $trigger['field']);
        $amount = (int) ($trigger['amount'] ?? 0);

        if ($day && $trigger['unit'] !== 'days') {
            $errors['trigger.unit'][] = 'This date has no time, so count in days.';
        }

        if ($day && blank($trigger['at'] ?? null)) {
            $errors['trigger.at'][] = 'Choose the time of day.';
        }

        if ($amount * self::UNITS[$trigger['unit']] > self::MAX_OFFSET) {
            $errors['trigger.amount'][] = 'This can be a year at most.';
        }

        if ($trigger['field'] === self::MADE && ($trigger['when'] === 'before' || $amount < 1)) {
            $errors['trigger.when'][] = 'Choose some time after it was made.';
        }

        return [
            'type' => self::DATE, 'field' => $trigger['field'], 'amount' => $amount, 'unit' => $trigger['unit'],
            'when' => $trigger['when'], 'at' => $day ? ($trigger['at'] ?? null) : null,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $condition
     * @return array<string, mixed>
     */
    private function condition(ContentCollection $collection, array $fields, array $condition): array
    {
        ['field' => $key, 'op' => $op, 'value' => $value] = $condition;

        if (! isset(self::operators($collection, $key)[$op])) {
            throw ValidationException::withMessages(['op' => 'Choose how to compare it.']);
        }

        if (! self::needsValue($op)) {
            $value = null;
        } elseif ($key === '@status') {
            in_array($value, array_column($collection->app()['statuses'], 'key'), true) || throw ValidationException::withMessages(['value' => 'Choose one of the statuses.']);
        } else {
            $value = $this->fixed($fields[$key], $value);
            $value !== null || throw ValidationException::withMessages(['value' => 'Fill in what to compare it with.']);
        }

        return ['field' => $key, 'op' => $op, 'value' => $value];
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function message(ContentCollection $collection, array $fields, array $action): array
    {
        $to = array_values(array_unique(array_filter($action['to'], is_string(...))));
        $staff = array_filter($to, fn (string $person) => str_starts_with($person, 'staff:'));
        $members = array_diff($to, $staff);
        $errors = [];

        if (array_diff($members, array_keys(self::recipients($collection))) !== []) {
            $errors['to'][] = 'Somebody on this list is no longer here. Choose again.';
        }

        if ($staff !== [] && $action['type'] === 'notify') {
            $errors['to'][] = 'Messages in an account are for members. Send staff an email.';
        } elseif (count($staff) > self::MAX_STAFF) {
            $errors['to'][] = 'Choose up to '.self::MAX_STAFF.' people.';
        } else {
            foreach ($staff as $person) {
                $user = User::query()->find((int) substr($person, 6));

                if ($user === null || ! self::isStaffFor($user, $collection)) {
                    $errors['to'] = ['Somebody on this list can no longer see this in the admin panel. Choose again.'];
                }
            }
        }

        foreach (array_intersect(['subject', 'message'], array_keys($action)) as $part) {
            preg_match_all(Placeholders::PATTERN, $action[$part], $matches);

            foreach (array_unique($matches[1]) as $key) {
                if (! isset($fields[$key]) && ! isset(self::WORDS[$key])) {
                    $errors[$part][] = "There is no field called {{{$key}}}.";
                } elseif (isset($fields[$key]) && ! $fields[$key]['public'] && $members !== []) {
                    $errors[$part][] = "“{$fields[$key]['label']}” is private, so it cannot go into a message to members.";
                }
            }
        }

        if (($action['page_id'] ?? null) !== null && ! Page::query()->whereKey($action['page_id'])->exists()) {
            $errors['page_id'][] = 'This page is gone. Choose another.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'type' => $action['type'], 'to' => $to,
            // One line: what is in it can never start another header.
            ...(isset($action['subject']) ? ['subject' => trim((string) preg_replace('/\s+/u', ' ', $action['subject']))] : []),
            'message' => trim($action['message']), 'page_id' => isset($action['page_id']) ? (int) $action['page_id'] : null,
        ];
    }

    /**
     * @param  array<string, array<string, mixed>>  $fields
     * @param  array<string, mixed>  $action
     * @return array<string, mixed>
     */
    private function create(ContentCollection $from, array $fields, array $action): array
    {
        $target = ContentCollection::query()->with('schema')->where('key', $action['collection'])->first();

        if ($target === null || ! $target->holdsRecords()) {
            throw ValidationException::withMessages(['collection' => 'This is no longer here. Choose again.']);
        }

        if ($target->is($from)) {
            throw ValidationException::withMessages(['collection' => 'It would set itself off again and again. Choose another collection.']);
        }

        $into = array_column($target->fields(), null, 'key');
        $values = [];
        $errors = [];

        foreach ($action['values'] ?? [] as $index => $item) {
            $key = is_array($item) ? ($item['field'] ?? null) : null;
            $source = $item['source'] ?? null;

            if (! is_string($key) || ! isset($into[$key]) || array_diff(array_keys($item), ['field', 'source', 'value']) !== []) {
                $errors["values.{$index}.field"][] = 'This field is no longer here. Choose again.';
            } elseif (isset($values[$key])) {
                $errors["values.{$index}.field"][] = 'This field is filled in twice.';
            } elseif (filled($source)) {
                is_string($source) && isset(self::sources($from, $into[$key])[$source])
                    ? $values[$key] = ['field' => $key, 'source' => $source, 'value' => null]
                    : $errors["values.{$index}.source"][] = 'This cannot go into that field. Choose again.';
            } elseif (! isset(self::settable($into)[$key])) {
                $errors["values.{$index}.source"][] = 'Choose where it comes from.';
            } else {
                try {
                    $values[$key] = ['field' => $key, 'source' => null, 'value' => $this->value($into[$key], $item['value'] ?? null)];
                } catch (ValidationException $e) {
                    $errors["values.{$index}.value"] = [$e->validator->errors()->first()];
                }
            }
        }

        $missing = array_filter($into, fn (array $field) => $field['required'] && $field['type'] !== 'boolean' && $field['default'] === null && ! isset($values[$field['key']]));

        if ($missing !== []) {
            $errors['collection'][] = 'Also fill in: '.implode(', ', array_column($missing, 'label')).'.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return ['type' => 'create', 'collection' => $target->key, 'owner' => $action['owner'], 'values' => array_values($values)];
    }

    /**
     * Something fixed for a field, or "now" for a date.
     *
     * @param  array<string, mixed>  $field
     */
    private function value(array $field, mixed $value): mixed
    {
        if (in_array($field['type'], ['date', 'datetime'], true)) {
            return blank($value) ? null : ($value === 'now' ? 'now' : throw ValidationException::withMessages(['value' => 'A date can only be emptied or set to the moment it runs.']));
        }

        return $this->fixed($field, $value);
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function fixed(array $field, mixed $value): mixed
    {
        try {
            return $this->fields->validate([['required' => false, 'default' => null] + $field], [$field['key'] => $value])[$field['key']];
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(['value' => $e->validator->errors()->first()]);
        }
    }

    /**
     * @return array<string, list<string>>
     */
    private function under(string $prefix, ValidationException $e): array
    {
        $errors = [];

        foreach ($e->errors() as $key => $messages) {
            $errors["{$prefix}.{$key}"] = $messages;
        }

        return $errors;
    }
}
