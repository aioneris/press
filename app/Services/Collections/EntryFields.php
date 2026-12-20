<?php

namespace App\Services\Collections;

use App\Blocks\RichText\RichTextRenderer;
use App\Blocks\RichText\RichTextValidator;
use App\Enums\EntryFieldType;
use App\Models\Setting;
use App\Services\Apps\AccessRules;
use App\Services\Apps\Relationships;
use App\Services\Website\PublicMedia;
use App\Support\SafeUrl;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Number;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use NumberFormatter;
use ResourceBundle;
use Throwable;

/**
 * Everything about a collection's fields: checking their definitions,
 * checking and normalising an entry's values, and preparing values for
 * filters, search and visitors. Knows nothing about drafts or publishing,
 * so it can serve other kinds of record later.
 *
 * Stored values: text, choice, email and url as strings; number as int or
 * float; money in whole minor units; boolean as bool; date as Y-m-d;
 * datetime as ISO 8601 in UTC; rich_text as a document; image and file as
 * media IDs (on records, app_files IDs); relationship as a list of IDs.
 */
class EntryFields
{
    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,39}$/';

    public const MAX_FIELDS = 50;

    public const MAX_OPTIONS = 100;

    /** Links one relationship field can hold. */
    public const MAX_LINKS = 20;

    /** What happens to a record or entry when something it links to is deleted. */
    public const ON_DELETE = ['clear', 'block', 'delete'];

    /** Names every entry already has. */
    public const BUILT_IN = ['title', 'slug', 'summary', 'image', 'url', 'published_at'];

    private const MAX_NUMBER = 1_000_000_000_000;

    public function __construct(
        private readonly RichTextValidator $richText,
        private readonly PublicMedia $media,
    ) {}

    // ---------------------------------------------------------------------
    // Definitions
    // ---------------------------------------------------------------------

    /**
     * Check field definitions and return them complete. A field without a
     * key is new and gets one made from its label.
     *
     * @param  array<array-key, mixed>  $fields
     * @param  array<string, string>  $used  Type of every key this collection ever had (typeKey()).
     * @param  bool  $records  The fields are of records, not published entries.
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    public function define(array $fields, array $used = [], bool $records = false): array
    {
        $fields = array_values($fields);

        Validator::make(['fields' => $fields], [
            'fields' => ['array', 'max:'.self::MAX_FIELDS],
            'fields.*' => ['array:key,label,type,help,required,public,searchable,filterable,sortable,options,currency,default,target,max,on_delete,once,see,change'],
            'fields.*.key' => ['nullable', 'string', 'regex:'.self::KEY_PATTERN, 'distinct', Rule::notIn(self::BUILT_IN)],
            'fields.*.label' => ['required', 'string', 'max:80'],
            'fields.*.type' => ['required', Rule::enum(EntryFieldType::class)],
            'fields.*.help' => ['nullable', 'string', 'max:255'],
            'fields.*.required' => ['nullable', 'boolean'],
            'fields.*.public' => ['nullable', 'boolean'],
            'fields.*.searchable' => ['nullable', 'boolean'],
            'fields.*.filterable' => ['nullable', 'boolean'],
            'fields.*.sortable' => ['nullable', 'boolean'],
            'fields.*.options' => ['nullable', 'array', 'list', 'max:'.self::MAX_OPTIONS],
            'fields.*.options.*' => ['array:value,label'],
            'fields.*.options.*.label' => ['required', 'string', 'max:80'],
            'fields.*.options.*.value' => ['nullable', 'string', 'max:60'],
            'fields.*.currency' => ['nullable', 'string', 'regex:/^[A-Z]{3}$/'],
            'fields.*.target' => ['nullable', 'string', 'regex:'.self::KEY_PATTERN],
            'fields.*.max' => ['nullable', 'integer', 'between:1,'.self::MAX_LINKS],
            'fields.*.on_delete' => ['nullable', Rule::in(self::ON_DELETE)],
            'fields.*.once' => ['nullable', 'boolean'],
            'fields.*.see' => ['nullable', 'array', 'list', 'max:20'],
            'fields.*.see.*' => ['string', 'regex:'.AccessRules::PATTERN],
            'fields.*.change' => ['nullable', 'array', 'list', 'max:20'],
            'fields.*.change.*' => ['string', 'regex:'.AccessRules::PATTERN],
        ], [], ['fields.*.label' => 'name', 'fields.*.type' => 'type', 'fields.*.currency' => 'currency', 'fields.*.options.*.label' => 'option'])->validate();

        $errors = [];
        $defined = [];
        $taken = [...array_fill_keys(self::BUILT_IN, true), ...array_fill_keys(array_keys($used), true), ...array_fill_keys(array_filter(array_column($fields, 'key')), true)];

        foreach ($fields as $index => $field) {
            $type = EntryFieldType::from($field['type']);
            $key = $field['key'] ?? null;
            $same = $type->value.($type === EntryFieldType::Relationship ? ':'.($field['target'] ?? '') : '');

            if (blank($key)) {
                $key = $this->freeKey((string) $field['label'], $taken);
                $taken[$key] = true;
            } elseif (isset($used[$key]) && $used[$key] !== $same) {
                $errors["fields.{$index}.type"][] = 'The kind of a field cannot change once it is saved. Add a new field instead.';
            }

            $public = (bool) ($field['public'] ?? true);
            $see = $records && $public ? array_values(array_unique($field['see'] ?? [])) : [];
            // Shown to some people only: like a private field, it must not show through search, filters or order.
            $open = $public && $see === [];

            $definition = [
                'key' => $key,
                'label' => trim((string) $field['label']),
                'type' => $type->value,
                'help' => filled($field['help'] ?? null) ? trim((string) $field['help']) : null,
                'required' => (bool) ($field['required'] ?? false),
                'public' => $public,
                // A private field must not show through search results, filters or the order of a list.
                'searchable' => $open && $type->searchable() && ($field['searchable'] ?? false),
                'filterable' => $open && $type->filterable() && ($field['filterable'] ?? false),
                'sortable' => $open && $type->sortable() && ($field['sortable'] ?? false),
                'options' => [],
                'currency' => null,
                'default' => null,
                'target' => null,
                'max' => null,
                'on_delete' => null,
                // Each person can have one record for each thing it links to.
                'once' => $records && $type === EntryFieldType::Relationship && ($field['once'] ?? false),
                'see' => $see,
                'change' => $records && $public ? array_values(array_unique($field['change'] ?? [])) : [],
            ];

            if ($type === EntryFieldType::Relationship) {
                $definition = ['target' => $field['target'] ?? null, 'max' => (int) ($field['max'] ?? 1), 'on_delete' => $field['on_delete'] ?? 'clear'] + $definition;

                if ($definition['target'] === null) {
                    $errors["fields.{$index}.target"][] = 'Choose the collection to link to.';
                }
            }

            if ($type === EntryFieldType::Choice) {
                $definition['options'] = $this->options($field['options'] ?? []);

                if ($definition['options'] === []) {
                    $errors["fields.{$index}.options"][] = 'Add at least one choice.';
                }
            }

            if ($type === EntryFieldType::Money) {
                $definition['currency'] = $field['currency'] ?? 'USD';

                if (! self::isCurrency($definition['currency'])) {
                    $errors["fields.{$index}.currency"][] = 'This is not a currency code, such as USD or EUR.';
                }
            }

            $default = $field['default'] ?? null;

            if ($default !== null && $default !== '' && $type->hasDefault() && ! isset($errors["fields.{$index}.currency"])) {
                try {
                    $definition['default'] = $this->validate([$definition], [$key => $default])[$key];
                } catch (ValidationException $e) {
                    $errors["fields.{$index}.default"][] = $e->validator->errors()->first();
                }
            }

            $defined[] = $definition;
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        return $defined;
    }

    /**
     * What may never change about a saved field: its kind, and for a link
     * the collection it points at.
     *
     * @param  array<string, mixed>  $field
     */
    public static function typeKey(array $field): string
    {
        return $field['type'].($field['type'] === EntryFieldType::Relationship->value ? ':'.($field['target'] ?? '') : '');
    }

    /**
     * @param  array<array-key, mixed>  $options
     * @return list<array{value: string, label: string}>
     */
    private function options(array $options): array
    {
        $result = [];

        foreach ($options as $option) {
            $label = trim((string) $option['label']);
            $value = filled($option['value'] ?? null) ? (string) $option['value'] : (Str::slug($label) ?: 'option');
            $base = $value;

            for ($n = 2; isset($result[$value]); $n++) {
                $value = "{$base}-{$n}";
            }

            $result[$value] = ['value' => $value, 'label' => $label];
        }

        return array_values($result);
    }

    /**
     * @param  array<string, true>  $taken
     */
    private function freeKey(string $label, array $taken): string
    {
        $base = Str::limit(trim((string) preg_replace('/^[^a-z]+/', '', Str::slug($label, '_')), '_'), 36, '') ?: 'field';
        $key = $base;

        for ($n = 2; isset($taken[$key]); $n++) {
            $key = "{$base}_{$n}";
        }

        return $key;
    }

    // ---------------------------------------------------------------------
    // Values
    // ---------------------------------------------------------------------

    /**
     * Check values against the fields and return them normalised, one for
     * every field (null when empty). Values of fields that no longer exist
     * are kept as they were in the previous version, so bringing a field
     * back brings its values back.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $previous
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(array $fields, array $values, array $previous = []): array
    {
        $fields = array_column($fields, null, 'key');

        if ($unknown = array_diff(array_keys($values), array_keys($fields), array_keys($previous))) {
            throw ValidationException::withMessages(['values' => 'Unknown field ['.implode(', ', $unknown).'].']);
        }

        $rules = [];
        $names = [];

        foreach ($fields as $key => $field) {
            $values[$key] = $this->fill($field, $values[$key] ?? null);
            $rules["values.{$key}"] = $this->rules($field);
            $names["values.{$key}"] = $field['label'];
        }

        $validator = Validator::make(['values' => $values], $rules, [], $names);

        $validator->after(function ($validator) use ($fields, $values): void {
            foreach ($fields as $key => $field) {
                if ($field['type'] === EntryFieldType::RichText->value && is_array($values[$key])) {
                    foreach ($this->richText->validate($values[$key]) as $message) {
                        $validator->errors()->add("values.{$key}", $message);
                    }
                }
            }
        });

        $validator->validate();

        $result = array_diff_key($previous, $fields);

        foreach ($fields as $key => $field) {
            $result[$key] = $this->normalise(EntryFieldType::from($field['type']), $values[$key]);
        }

        return $result;
    }

    /**
     * The entry's value for each field, with defaults for fields it was
     * saved without.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    public function resolve(array $fields, array $values): array
    {
        $resolved = [];

        foreach ($fields as $field) {
            $resolved[$field['key']] = $this->fill($field, $values[$field['key']] ?? null);
        }

        return $resolved;
    }

    /**
     * Media used by an entry's values, keyed by path in the snapshot. Works
     * from the stored values alone, so it also covers retired fields.
     *
     * @param  array<string, mixed>  $values
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, int>
     */
    public function mediaReferences(array $values, array $fields): array
    {
        $types = array_column($fields, 'type', 'key');
        $references = [];

        foreach ($values as $key => $value) {
            if (is_array($value) && isset($value['type'])) {
                foreach ($this->richText->mediaReferences($value) as $path => $id) {
                    $references["values.{$key}.{$path}"] = $id;
                }
            } elseif (is_int($value) && (EntryFieldType::tryFrom($types[$key] ?? '')?->isMedia() ?? false)) {
                $references["values.{$key}"] = $value;
            }
        }

        return $references;
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function fill(array $field, mixed $value): mixed
    {
        if ($value === '' || $value === [] || (is_string($value) && trim($value) === '')) {
            $value = null;
        }

        if ($field['type'] === EntryFieldType::RichText->value && is_array($value) && $this->emptyDocument($value)) {
            $value = null;
        }

        $value ??= $field['default'] ?? null;

        return $field['type'] === EntryFieldType::Boolean->value ? ($value ?? false) : $value;
    }

    /**
     * @param  array<string, mixed>  $document
     */
    private function emptyDocument(array $document): bool
    {
        return ($document['type'] ?? null) === 'doc'
            && trim($this->richText->plainText($document)) === ''
            && $this->richText->mediaReferences($document) === [];
    }

    /**
     * @param  array<string, mixed>  $field
     * @return list<mixed>
     */
    private function rules(array $field): array
    {
        $rules = [$field['required'] && $field['type'] !== EntryFieldType::Boolean->value ? 'required' : 'nullable'];

        return [...$rules, ...match (EntryFieldType::from($field['type'])) {
            EntryFieldType::Text => ['string', 'max:5000'],
            EntryFieldType::RichText => ['array'],
            EntryFieldType::Number => ['numeric', 'decimal:0,6', 'between:-'.self::MAX_NUMBER.','.self::MAX_NUMBER],
            EntryFieldType::Money => ['integer', 'between:0,'.self::MAX_NUMBER],
            EntryFieldType::Boolean => ['boolean'],
            EntryFieldType::Date => ['string', 'date_format:Y-m-d'],
            EntryFieldType::DateTime => ['string', 'date'],
            EntryFieldType::Choice => ['string', Rule::in(array_column($field['options'], 'value'))],
            EntryFieldType::Email => ['string', 'max:255', 'email'],
            EntryFieldType::Url => ['string', 'max:2048', function (string $attribute, mixed $value, callable $fail): void {
                if (! SafeUrl::isSafe($value, allowRelative: false) || ! str_starts_with(strtolower((string) $value), 'http')) {
                    $fail('Enter a full web address, starting with https://.');
                }
            }],
            EntryFieldType::Image, EntryFieldType::File => ['integer', 'min:1'],
            EntryFieldType::Relationship => ['array', 'list', 'max:'.$field['max'], function (string $attribute, mixed $value, callable $fail): void {
                if (! is_array($value) || array_filter($value, fn ($id) => ! is_int($id) || $id < 1) !== [] || count(array_unique($value)) !== count($value)) {
                    $fail('Choose from the list.');
                }
            }],
        }];
    }

    private function normalise(EntryFieldType $type, mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }

        return match ($type) {
            EntryFieldType::Number => (float) $value == (int) $value ? (int) $value : (float) $value,
            EntryFieldType::Money, EntryFieldType::Image, EntryFieldType::File => (int) $value,
            EntryFieldType::Boolean => (bool) $value,
            EntryFieldType::DateTime => Carbon::parse($value, 'UTC')->utc()->format('Y-m-d\TH:i:s\Z'),
            EntryFieldType::RichText, EntryFieldType::Relationship => $value,
            default => trim((string) $value),
        };
    }

    // ---------------------------------------------------------------------
    // Lists and search
    // ---------------------------------------------------------------------

    /**
     * The entry_values column and value that filters and sorting use, or
     * null when there is nothing to index.
     *
     * @param  array<string, mixed>  $field
     * @return array{column: string, value: mixed}|null
     */
    public function indexValue(array $field, mixed $value): ?array
    {
        $type = EntryFieldType::from($field['type']);
        $column = $type->column();

        if ($column === null || $value === null) {
            return null;
        }

        return ['column' => $column, 'value' => match ($type) {
            EntryFieldType::Boolean => $value ? 1 : 0,
            EntryFieldType::Text => mb_strtolower(mb_substr((string) $value, 0, 191)),
            EntryFieldType::Date => $value.' 00:00:00',
            EntryFieldType::DateTime => Carbon::parse($value)->utc()->format('Y-m-d H:i:s'),
            default => $value,
        }];
    }

    /**
     * Words visitors can find the entry by: searchable public fields only.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values
     */
    public function searchText(array $fields, array $values): string
    {
        $parts = [];

        foreach ($fields as $field) {
            $value = $values[$field['key']] ?? null;

            if (! $field['public'] || ! $field['searchable'] || $value === null) {
                continue;
            }

            $parts[] = match (EntryFieldType::from($field['type'])) {
                EntryFieldType::RichText => is_array($value) ? $this->richText->plainText($value) : '',
                EntryFieldType::Choice => (string) $this->optionLabel($field, $value),
                default => (string) $value,
            };
        }

        return trim((string) preg_replace('/\s+/u', ' ', implode(' ', $parts)));
    }

    // ---------------------------------------------------------------------
    // What visitors see
    // ---------------------------------------------------------------------

    /**
     * One field for the website, or null when it is empty. Private fields
     * are the caller's to leave out (ContentCollection::publicFields()).
     *
     * @param  array<string, mixed>  $field
     * @return array{key: string, label: string, type: string, text: string|null, html: string|null, image: array<string, mixed>|null, url: string|null, links?: list<array{label: string, url: string|null}>}|null
     */
    public function present(array $field, mixed $value, bool $waiting = false): ?array
    {
        if ($value === null) {
            return null;
        }

        $type = EntryFieldType::from($field['type']);
        $shown = ['text' => null, 'html' => null, 'image' => null, 'url' => null];

        if ($type === EntryFieldType::Relationship) {
            $links = app(Relationships::class)->published($field, (array) $value);

            return $links === [] ? null : self::links($field, $links);
        }

        if ($type === EntryFieldType::RichText) {
            $shown['html'] = is_array($value) ? (new RichTextRenderer($this->media))->render($value)['html'] : null;
        } elseif ($type === EntryFieldType::Image) {
            $shown['image'] = $this->media->image($value, waiting: $waiting);
        } elseif ($type === EntryFieldType::File) {
            $file = $this->media->file($value, waiting: $waiting);
            $shown['url'] = $file['url'] ?? null;
            $shown['text'] = $file['name'] ?? null;
        } else {
            $shown['text'] = $this->text($field, $value);
            $shown['url'] = match ($type) {
                EntryFieldType::Email => 'mailto:'.$value,
                EntryFieldType::Url => (string) $value,
                default => null,
            };
        }

        if (array_filter($shown, fn ($part) => $part !== null && $part !== '') === []) {
            return null;
        }

        return ['key' => $field['key'], 'label' => $field['label'], 'type' => $type->value, ...$shown];
    }

    /**
     * @param  array<string, mixed>  $field
     * @param  list<array{label: string, url: string|null}>  $links
     * @return array{key: string, label: string, type: string, text: string, html: null, image: null, url: null, links: list<array{label: string, url: string|null}>}
     */
    public static function links(array $field, array $links): array
    {
        return [
            'key' => $field['key'], 'label' => $field['label'], 'type' => EntryFieldType::Relationship->value,
            'text' => implode(', ', array_column($links, 'label')), 'html' => null, 'image' => null, 'url' => null, 'links' => $links,
        ];
    }

    /**
     * A value as plain text, for placeholders and cards.
     *
     * @param  array<string, mixed>  $field
     */
    public function text(array $field, mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        return match (EntryFieldType::from($field['type'])) {
            EntryFieldType::RichText => is_array($value) ? trim($this->richText->plainText($value)) : null,
            EntryFieldType::Number => Number::format($value, maxPrecision: 6, locale: app()->getLocale()) ?: (string) $value,
            EntryFieldType::Money => self::formatMoney((int) $value, (string) $field['currency']),
            EntryFieldType::Boolean => $value ? __('Yes') : __('No'),
            EntryFieldType::Date => Carbon::parse($value, 'UTC')->locale(app()->getLocale())->isoFormat('LL'),
            EntryFieldType::DateTime => $this->dateTime((string) $value),
            EntryFieldType::Choice => $this->optionLabel($field, $value),
            EntryFieldType::Url => (string) preg_replace('#^https?://(www\.)?|/$#i', '', (string) $value),
            EntryFieldType::Image => $this->media->image($value)['alt'] ?? null,
            EntryFieldType::File => $this->media->file($value)['name'] ?? null,
            EntryFieldType::Relationship => implode(', ', array_column(app(Relationships::class)->published($field, (array) $value), 'label')) ?: null,
            default => (string) $value,
        };
    }

    private function dateTime(string $value): string
    {
        try {
            $time = Carbon::parse($value, 'UTC')->timezone(self::timezone());
        } catch (Throwable) {
            $time = Carbon::parse($value, 'UTC');
        }

        return $time->locale(app()->getLocale())->isoFormat('LLL');
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function optionLabel(array $field, mixed $value): ?string
    {
        return array_column($field['options'], 'label', 'value')[$value] ?? null;
    }

    /**
     * Dates and times are entered and shown in the website's time zone.
     */
    public static function timezone(): string
    {
        return (string) (Setting::getValue('site.timezone') ?: config('app.timezone'));
    }

    // ---------------------------------------------------------------------
    // Money
    // ---------------------------------------------------------------------

    public static function isCurrency(string $code): bool
    {
        return (bool) preg_match('/^[A-Z]{3}$/', $code)
            && ResourceBundle::create('en', 'ICUDATA-curr')?->get('Currencies')?->get($code) !== null;
    }

    /**
     * Digits after the decimal point: 2 for USD, 0 for JPY, 3 for KWD.
     */
    public static function currencyDigits(string $currency): int
    {
        return (new NumberFormatter("en@currency={$currency}", NumberFormatter::CURRENCY))->getAttribute(NumberFormatter::FRACTION_DIGITS);
    }

    /**
     * "1250.5" => 125050 (USD). Null when it is not an amount.
     */
    public static function toMinorUnits(mixed $amount, string $currency): ?int
    {
        $amount = is_string($amount) ? str_replace([',', ' '], '', $amount) : $amount;

        return is_numeric($amount) ? (int) round((float) $amount * 10 ** self::currencyDigits($currency)) : null;
    }

    public static function toMajorUnits(int $minor, string $currency): string
    {
        $digits = self::currencyDigits($currency);

        return number_format($minor / 10 ** $digits, $digits, '.', '');
    }

    private static function formatMoney(int $minor, string $currency): string
    {
        $digits = self::currencyDigits($currency);
        $whole = $minor % 10 ** $digits === 0;

        // "$250,000" reads better than "$250,000.00".
        return (string) Number::currency($minor / 10 ** $digits, $currency, app()->getLocale(), $whole ? 0 : $digits);
    }
}
