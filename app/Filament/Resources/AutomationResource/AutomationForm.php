<?php

namespace App\Filament\Resources\AutomationResource;

use App\Models\Automation;
use App\Models\ContentCollection;
use App\Models\Page;
use App\Services\Automations\Definition;
use App\Services\Collections\EntryFields;
use Closure;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Validation\ValidationException;

/**
 * The automation form, and the way between what it holds and a definition
 * (App\Services\Automations\Definition). Choices come from the collection
 * picked at the top; the server checks them all again.
 */
final class AutomationForm
{
    /**
     * @return array<int, mixed>
     */
    public static function schema(): array
    {
        return [
            Section::make('When')
                ->icon('heroicon-o-bolt')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('name')->required()->maxLength(120)->placeholder('Tell the employer about a new application')->columnSpanFull(),
                    Select::make('collection_id')
                        ->label('In')
                        ->required()
                        ->options(fn () => ContentCollection::query()->orderBy('name')->pluck('name', 'id')->all())
                        ->disabledOn('edit')
                        ->live()
                        // Everything below speaks of the collection's fields.
                        ->afterStateUpdated(function (Set $set): void {
                            $set('trigger', ['type' => null]);
                            $set('conditions', []);
                            $set('actions', []);
                        }),
                    Select::make('trigger.type')
                        ->label('When it runs')
                        ->required()
                        ->live()
                        ->options(self::from(fn (ContentCollection $collection) => Definition::triggers($collection)))
                        ->afterStateUpdated(function (Set $set, ?string $state): void {
                            $set('trigger', ['type' => $state, ...($state === Definition::DATE ? ['amount' => 1, 'unit' => 'days', 'when' => 'before', 'field' => null, 'at' => '09:00'] : [])]);
                        })
                        ->visible(fn (Get $get) => filled($get('collection_id'))),
                    Select::make('trigger.from')->label('From')->multiple()->placeholder('Any status')->options(self::from(self::statuses(...)))
                        ->visible(fn (Get $get) => $get('trigger.type') === Definition::STATUS_CHANGED),
                    Select::make('trigger.to')->label('To')->multiple()->placeholder('Any status')->options(self::from(self::statuses(...)))
                        ->visible(fn (Get $get) => $get('trigger.type') === Definition::STATUS_CHANGED),
                    Toggle::make('trigger.again')->label('Also when a later change to it is published')
                        ->visible(fn (Get $get) => $get('trigger.type') === Definition::PUBLISHED),
                    Group::make([
                        TextInput::make('trigger.amount')->label('How long')->numeric()->integer()->minValue(0)->default(1)->required(),
                        Select::make('trigger.unit')->label('In')->options(['minutes' => 'minutes', 'hours' => 'hours', 'days' => 'days'])->default('days')->selectablePlaceholder(false)->required(),
                        Select::make('trigger.when')->label('Before or after')->options(['before' => 'before', 'after' => 'after'])->default('before')->selectablePlaceholder(false)->required(),
                        Select::make('trigger.field')->label('Date')->options(self::from(fn (ContentCollection $collection) => Definition::dates($collection)))->live()->required(),
                        TimePicker::make('trigger.at')->label('Time of day')->seconds(false)->format('H:i')->default('09:00')->required()
                            ->helperText(fn () => 'In your website’s time zone, '.EntryFields::timezone().'.')
                            ->visible(fn (Get $get) => ($collection = self::collection($get)) !== null && Definition::isWholeDay($collection, $get('trigger.field'))),
                    ])
                        ->columns(['default' => 2, 'lg' => 5])
                        ->columnSpanFull()
                        ->visible(fn (Get $get) => $get('trigger.type') === Definition::DATE),
                ]),
            Section::make('Only if')
                ->icon('heroicon-o-funnel')
                ->description('Leave empty to always run. With more than one, all of them must be true.')
                ->visible(fn (Get $get) => filled($get('collection_id')))
                ->schema([
                    Repeater::make('conditions')
                        ->hiddenLabel()
                        ->schema([
                            Select::make('field')->hiddenLabel()->placeholder('Field')->required()->live()
                                ->options(self::from(fn (ContentCollection $collection) => Definition::conditionFields($collection)))
                                ->afterStateUpdated(fn (Set $set) => [$set('op', null), $set('value', null)]),
                            Select::make('op')->hiddenLabel()->placeholder('is…')->required()->live()
                                ->options(fn (Get $get) => ($collection = self::collection($get)) === null ? [] : Definition::operators($collection, $get('field'))),
                            Group::make(self::value(fn (Get $get) => self::conditionField($get)))
                                ->visible(fn (Get $get) => Definition::needsValue($get('op'))),
                        ])
                        ->columns(['default' => 1, 'md' => 3])
                        ->defaultItems(0)
                        ->maxItems(Definition::MAX_CONDITIONS)
                        ->reorderable(false)
                        ->addActionLabel('Add a condition'),
                ]),
            Section::make('Do this')
                ->icon('heroicon-o-play')
                ->description('From top to bottom.')
                ->visible(fn (Get $get) => filled($get('collection_id')))
                ->schema([
                    Builder::make('actions')
                        ->hiddenLabel()
                        ->required()
                        ->blocks(fn (Get $get) => self::blocks($get))
                        ->maxItems(Definition::MAX_ACTIONS)
                        ->blockNumbers()
                        ->reorderableWithButtons()
                        ->collapsible()
                        ->addActionLabel('Add something to do'),
                ]),
        ];
    }

    /**
     * @return list<Block>
     */
    private static function blocks(Get $get): array
    {
        $collection = self::collection($get);
        $records = $collection?->holdsRecords() ?? false;

        return [
            Block::make('email')->label('Send an email')->icon('heroicon-o-envelope')->columns(['default' => 1, 'md' => 2])->schema([
                self::people(true),
                self::page(),
                TextInput::make('subject')->required()->maxLength(150)->columnSpanFull(),
                Textarea::make('message')->required()->rows(5)->maxLength(5000)->columnSpanFull(),
                self::words(true),
            ]),
            Block::make('notify')->label('Leave a message in their account')->icon('heroicon-o-bell')->columns(['default' => 1, 'md' => 2])->schema([
                self::people(false),
                self::page(),
                Textarea::make('message')->required()->rows(2)->maxLength(300)->columnSpanFull(),
                self::words(false),
            ]),
            ...($records && $collection->app()['statuses'] !== [] ? [
                Block::make('status')->label('Change the status')->icon('heroicon-o-flag')->schema([
                    Select::make('status')->label('New status')->required()->options(self::from(self::statuses(...))),
                ]),
            ] : []),
            ...($records ? [
                Block::make('set_field')->label('Fill in a field')->icon('heroicon-o-pencil-square')->columns(['default' => 1, 'md' => 2])->schema([
                    Select::make('field')->required()->live()
                        ->options(self::from(fn (ContentCollection $from) => array_column(Definition::settable(array_column($from->fields(), null, 'key')), 'label', 'key')))
                        ->afterStateUpdated(fn (Set $set) => $set('value', null)),
                    Group::make(self::value(fn (Get $get) => self::field(self::collection($get), $get('field')), fixed: true)),
                ]),
            ] : []),
            Block::make('create')->label('Add a record somewhere else')->icon('heroicon-o-document-plus')->columns(['default' => 1, 'md' => 2])->schema([
                Select::make('collection')->label('Add to')->required()->live()
                    ->options(fn (Get $get) => ContentCollection::query()->where('kind', ContentCollection::KIND_RECORD)->whereKeyNot((int) self::collection($get)?->getKey())->orderBy('name')->pluck('name', 'key')->all())
                    ->afterStateUpdated(fn (Set $set) => $set('values', [])),
                Select::make('owner')->label('Belongs to')->options(['same' => 'The same member', 'nobody' => 'Nobody'])->default('same')->selectablePlaceholder(false)->required(),
                Repeater::make('values')
                    ->label('Fill in')
                    ->columnSpanFull()
                    ->visible(fn (Get $get) => filled($get('collection')))
                    ->table([TableColumn::make('Field'), TableColumn::make('With'), TableColumn::make('Or this')])
                    ->compact()
                    ->schema([
                        Select::make('field')->required()->live()
                            ->options(fn (Get $get) => array_column(self::target($get)?->fields() ?? [], 'label', 'key'))
                            ->afterStateUpdated(fn (Set $set) => [$set('source', null), $set('value', null)]),
                        Select::make('source')->placeholder('Something fixed')->live()
                            ->options(fn (Get $get) => ($from = self::collection($get)) === null || ($field = self::field(self::target($get), $get('field'))) === null ? [] : Definition::sources($from, $field)),
                        Group::make(self::value(fn (Get $get) => self::field(self::target($get), $get('field')), fixed: true))
                            ->visible(fn (Get $get) => blank($get('source'))),
                    ])
                    ->defaultItems(0)
                    ->reorderable(false)
                    ->addActionLabel('Add a field'),
            ]),
        ];
    }

    private static function people(bool $staff): Select
    {
        return Select::make('to')->label('To')->multiple()->required()
            ->options(self::from(fn (ContentCollection $collection) => Definition::recipients($collection) + ($staff ? Definition::staff($collection) : [])));
    }

    private static function page(): Select
    {
        return Select::make('page_id')->label('Members open it on')->placeholder('No link')->searchable()
            ->options(fn () => Page::query()->live()->orderBy('published_slug')->limit(200)->get()->mapWithKeys(fn (Page $page) => [$page->getKey() => (string) $page->draft_title])->all())
            ->getOptionLabelUsing(fn (mixed $value) => Page::query()->find($value)?->draft_title)
            ->helperText('A page with an App item block for this collection.');
    }

    private static function words(bool $staff): Text
    {
        return Text::make(function (Get $get) use ($staff): string {
            $collection = self::collection($get);
            $fields = array_filter($collection?->fields() ?? [], fn (array $field) => ! in_array($field['type'], ['image', 'file'], true));
            $list = fn (array $keys): string => implode(', ', array_map(fn (string $key) => "{{{$key}}}", array_unique($keys)));
            $private = $staff ? array_column(array_filter($fields, fn (array $field) => ! $field['public']), 'key') : [];

            return 'You can use '.$list([...array_keys(Definition::WORDS), ...array_column(array_filter($fields, fn (array $field) => $field['public']), 'key')]).'.'
                .($private === [] ? '' : ' Only when it goes to staff alone: '.$list($private).'.')
                .' Each person only reads what they are allowed to see.';
        })->color('gray')->columnSpanFull();
    }

    /**
     * Inputs for a value, one of them shown: which one depends on the field.
     *
     * @param  Closure(Get): (array<string, mixed>|null)  $field
     * @param  bool  $fixed  Something to fill in, where a date can only be the moment it runs.
     * @return list<Select|TextInput>
     */
    private static function value(Closure $field, bool $fixed = false): array
    {
        $type = fn (Get $get): ?string => $field($get)['type'] ?? null;
        $choices = fn (Get $get): array => match ($type($get)) {
            'choice' => array_column($field($get)['options'], 'label', 'value'),
            'boolean' => ['yes' => 'Yes', 'no' => 'No'],
            'date', 'datetime' => $fixed ? ['now' => 'The moment it runs'] : [],
            default => [],
        };
        $chosen = ['choice', 'boolean', ...($fixed ? ['date', 'datetime'] : [])];

        return [
            Select::make('value')->hiddenLabel()->placeholder($fixed ? 'Empty' : 'Choose')->options($choices)
                ->key('value-choice')
                ->visible(fn (Get $get) => in_array($type($get), $chosen, true)),
            TextInput::make('value')->hiddenLabel()->placeholder($fixed ? 'Empty' : 'Value')->maxLength(5000)
                ->key('value-text')
                ->prefix(fn (Get $get) => $type($get) === 'money' ? $field($get)['currency'] : null)
                ->visible(fn (Get $get) => in_array($type($get), ['text', 'email', 'url', 'number', 'money'], true)),
        ];
    }

    // ---------------------------------------------------------------------
    // Between the form and the definition
    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function toInput(ContentCollection $collection, array $data): array
    {
        $fields = array_column($collection->fields(), null, 'key');
        $status = ['type' => 'choice', 'currency' => null];
        $trigger = array_intersect_key((array) ($data['trigger'] ?? []), array_flip(match ($data['trigger']['type'] ?? null) {
            Definition::STATUS_CHANGED => ['type', 'from', 'to'],
            Definition::PUBLISHED => ['type', 'again'],
            Definition::DATE => ['type', 'field', 'amount', 'unit', 'when', 'at'],
            default => ['type'],
        }));

        if (is_string($trigger['at'] ?? null)) {
            $trigger['at'] = substr($trigger['at'], 0, 5);
        }

        return [
            'trigger' => $trigger,
            'conditions' => array_map(fn (array $condition) => [
                'field' => $condition['field'] ?? null, 'op' => $condition['op'] ?? null,
                'value' => self::store(($condition['field'] ?? null) === '@status' ? $status : ($fields[$condition['field'] ?? ''] ?? null), $condition['value'] ?? null),
            ], array_values((array) ($data['conditions'] ?? []))),
            'actions' => array_map(function (array $action) use ($fields): array {
                $input = ['type' => $action['type'] ?? null, ...(array) ($action['data'] ?? [])];

                if (isset($input['page_id'])) {
                    $input['page_id'] = (int) $input['page_id'];
                }

                if ($input['type'] === 'set_field') {
                    $input['value'] = self::store($fields[$input['field'] ?? ''] ?? null, $input['value'] ?? null);
                }

                if ($input['type'] === 'create') {
                    $into = array_column(ContentCollection::query()->with('schema')->where('key', $input['collection'] ?? '')->first()?->fields() ?? [], null, 'key');
                    $input['values'] = array_map(fn (array $item) => [
                        'field' => $item['field'] ?? null, 'source' => $item['source'] ?? null,
                        'value' => filled($item['source'] ?? null) ? null : self::store($into[$item['field'] ?? ''] ?? null, $item['value'] ?? null),
                    ], array_values((array) ($input['values'] ?? [])));
                }

                return $input;
            }, array_values((array) ($data['actions'] ?? []))),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function toForm(Automation $automation): array
    {
        $definition = $automation->version->definition ?? ['trigger' => [], 'conditions' => [], 'actions' => []];
        $fields = array_column($automation->collection->fields(), null, 'key');

        return [
            'name' => $automation->name,
            'collection_id' => $automation->collection_id,
            'trigger' => $definition['trigger'],
            'conditions' => array_map(fn (array $condition) => ['value' => self::show($fields[$condition['field']] ?? null, $condition['value'])] + $condition, $definition['conditions']),
            'actions' => array_map(function (array $action) use ($fields): array {
                $data = array_diff_key($action, ['type' => true]);

                if ($action['type'] === 'set_field') {
                    $data['value'] = self::show($fields[$action['field']] ?? null, $action['value']);
                }

                if ($action['type'] === 'create') {
                    $into = array_column(ContentCollection::query()->with('schema')->where('key', $action['collection'])->first()?->fields() ?? [], null, 'key');
                    $data['values'] = array_map(fn (array $item) => ['value' => self::show($into[$item['field']] ?? null, $item['value'])] + $item, $action['values']);
                }

                return ['type' => $action['type'], 'data' => $data];
            }, $definition['actions']),
        ];
    }

    /**
     * Points errors at the form's own names for conditions and actions.
     *
     * @param  array<string, mixed>  $state
     */
    public static function errors(ValidationException $e, array $state): ValidationException
    {
        $errors = [];

        foreach ($e->errors() as $key => $messages) {
            $parts = explode('.', $key);
            $items = in_array($parts[0], ['conditions', 'actions'], true) ? (array) ($state[$parts[0]] ?? []) : [];

            if (isset($parts[1]) && ($item = array_keys($items)[(int) $parts[1]] ?? null) !== null) {
                $path = [$parts[0], $item];

                if ($parts[0] === 'actions') {
                    $path[] = 'data';
                    $type = $items[$item]['type'] ?? '';
                    $rest = array_slice($parts, 2);

                    if (($rest[0] ?? null) === 'values' && isset($rest[1])) {
                        $rest[1] = array_keys((array) ($items[$item]['data']['values'] ?? []))[(int) $rest[1]] ?? $rest[1];
                    }

                    // What is wrong with the whole action shows at its first input.
                    $path = [...$path, ...($rest === [] || $rest === ['type'] ? [['email' => 'to', 'notify' => 'to', 'status' => 'status', 'create' => 'collection'][$type] ?? 'field'] : $rest)];
                } else {
                    $path = [...$path, ...array_slice($parts, 2)];
                }

                $key = implode('.', $path);
            }

            $errors["data.{$key}"] = [...$errors["data.{$key}"] ?? [], ...$messages];
        }

        return ValidationException::withMessages($errors);
    }

    /**
     * One line about what an automation does.
     */
    public static function summary(Automation $automation): string
    {
        $definition = $automation->version?->definition;

        if ($definition === null) {
            return $automation->collection->name;
        }

        $trigger = $definition['trigger'];
        $statuses = self::statuses($automation->collection);
        $when = match ($trigger['type']) {
            Definition::DATE => "{$trigger['amount']} {$trigger['unit']} {$trigger['when']} “".(Definition::dates($automation->collection)[$trigger['field']] ?? $trigger['field']).'”',
            Definition::STATUS_CHANGED => $trigger['to'] === [] ? 'Its status changes' : 'It becomes '.implode(' or ', array_map(fn (string $key) => $statuses[$key] ?? $key, $trigger['to'])),
            default => Definition::triggers($automation->collection)[$trigger['type']] ?? '',
        };
        $do = ['email' => 'send an email', 'notify' => 'leave a message', 'status' => 'change the status', 'set_field' => 'fill in a field', 'create' => 'add a record'];

        return "{$automation->collection->name}: {$when} → ".implode(', ', array_unique(array_map(fn (array $action) => $do[$action['type']], $definition['actions'])));
    }

    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>|null  $field
     */
    private static function store(?array $field, mixed $value): mixed
    {
        if ($field === null || $value === null || $value === '') {
            return null;
        }

        return match ($field['type']) {
            'number' => is_numeric($value) ? $value + 0 : $value,
            'money' => EntryFields::toMinorUnits($value, $field['currency']) ?? $value,
            'boolean' => is_bool($value) ? $value : $value === 'yes',
            default => $value,
        };
    }

    /**
     * @param  array<string, mixed>|null  $field
     */
    private static function show(?array $field, mixed $value): mixed
    {
        return match (true) {
            $value === null || $field === null => $value,
            $field['type'] === 'money' => EntryFields::toMajorUnits((int) $value, $field['currency']),
            $field['type'] === 'boolean' => $value ? 'yes' : 'no',
            default => $value,
        };
    }

    /**
     * Options that come from the chosen collection.
     *
     * @param  callable(ContentCollection): array<string, string>  $options
     */
    private static function from(callable $options): Closure
    {
        return fn (Get $get): array => ($collection = self::collection($get)) === null ? [] : $options($collection);
    }

    private static function collection(Get $get): ?ContentCollection
    {
        $id = $get('data.collection_id', isAbsolute: true);

        return blank($id) ? null : once(fn () => ContentCollection::query()->with('schema')->find((int) $id));
    }

    /**
     * Where the action this input is in adds a record: the field sits in
     * the list itself or in a group within it.
     */
    private static function target(Get $get): ?ContentCollection
    {
        $key = $get('../../collection');

        return is_string($key) && $key !== '' ? once(fn () => ContentCollection::query()->with('schema')->where('key', $key)->first()) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function field(?ContentCollection $collection, mixed $key): ?array
    {
        return is_string($key) ? (array_column($collection?->fields() ?? [], null, 'key')[$key] ?? null) : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function conditionField(Get $get): ?array
    {
        $collection = self::collection($get);

        if ($collection !== null && $get('field') === '@status') {
            return ['type' => 'choice', 'options' => array_map(fn (array $status) => ['value' => $status['key'], 'label' => $status['label']], $collection->app()['statuses'])];
        }

        return self::field($collection, $get('field'));
    }

    /**
     * @return array<string, string>
     */
    private static function statuses(ContentCollection $collection): array
    {
        return array_column($collection->app()['statuses'], 'label', 'key');
    }
}
