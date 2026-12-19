<?php

namespace App\Filament\Content;

use App\Blocks\RichText\RichTextNormalizer;
use App\Enums\EntryFieldType;
use App\Models\ContentCollection;
use App\Services\Apps\Relationships;
use App\Services\Collections\EntryFields;
use App\Services\Content\ContentValidator;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Field;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * Editor for a collection's entries, built from the collection's fields.
 */
final class EntryForm
{
    public function __construct(private readonly RichTextNormalizer $normalizer) {}

    /**
     * @return array<int, mixed>
     */
    public function schema(ContentCollection $collection): array
    {
        $prefix = $collection->path === null ? null : '/'.$collection->path.'/';

        return [
            Hidden::make('collection_id')->default($collection->getKey()),
            Grid::make(['default' => 1, 'lg' => 3])
                ->columnSpanFull()
                ->schema([
                    Group::make([
                        Section::make()->schema([
                            TextInput::make('title')
                                ->required()
                                ->maxLength(200)
                                ->live(onBlur: true)
                                ->afterStateUpdated(function (Set $set, Get $get, ?string $state, string $operation): void {
                                    if ($operation === 'create' && blank($get('slug'))) {
                                        $set('slug', Str::slug((string) $state));
                                    }
                                }),
                            TextInput::make('slug')
                                ->label($prefix === null ? 'Short name' : 'URL')
                                ->prefix($prefix === null ? null : url($prefix).'/')
                                ->required()
                                ->maxLength(120)
                                ->regex(ContentValidator::SLUG_PATTERN)
                                ->helperText('Lowercase letters, numbers and dashes.'),
                            Textarea::make('excerpt')->label('Summary')->rows(2)->maxLength(500)
                                ->helperText('Shown in lists, and as the search description when none is set.'),
                        ]),
                        Section::make('Details')
                            ->visible($collection->fields() !== [])
                            ->columns(['default' => 1, 'md' => 2])
                            ->schema(array_map($this->component(...), $collection->fields())),
                    ])->columnSpan(['lg' => 2]),
                    Group::make([
                        ContentForm::statusSection(),
                        ContentForm::visibility(),
                        Section::make('Featured image')->schema([
                            MediaPicker::make('featured_image_id', 'Image')->hiddenLabel(),
                        ]),
                    ])->columnSpan(['lg' => 1]),
                ]),
            ContentForm::sharing($prefix ?? '/', hasExcerpt: true)->visible($prefix !== null),
        ];
    }

    /**
     * The input for one field, for an entry or (App\Filament\Resources\AppRecordResource) a record.
     *
     * @param  array<string, mixed>  $field
     */
    public function component(array $field): Field
    {
        $name = "values.{$field['key']}";
        $type = EntryFieldType::from($field['type']);

        $component = match ($type) {
            EntryFieldType::Text => Textarea::make($name)->rows(1)->autosize()->maxLength(5000),
            EntryFieldType::RichText => RichEditor::make($name)->json()->fileAttachments(false)->columnSpanFull()->toolbarButtons([
                ['bold', 'italic', 'underline', 'strike', 'link', 'code'],
                ['h2', 'h3', 'blockquote', 'bulletList', 'orderedList'],
                ['undo', 'redo'],
            ]),
            EntryFieldType::Number => TextInput::make($name)->numeric()->step('any'),
            EntryFieldType::Money => TextInput::make($name)->numeric()->minValue(0)->step('any')->prefix($field['currency']),
            EntryFieldType::Boolean => Toggle::make($name)->inline(false),
            EntryFieldType::Date => DatePicker::make($name)->native(false)->format('Y-m-d'),
            EntryFieldType::DateTime => DateTimePicker::make($name)->native(false)->seconds(false)->timezone(EntryFields::timezone()),
            EntryFieldType::Choice => Select::make($name)->options(array_column($field['options'], 'label', 'value'))->native(false),
            EntryFieldType::Email => TextInput::make($name)->email()->maxLength(255),
            EntryFieldType::Url => TextInput::make($name)->url()->maxLength(2048)->placeholder('https://'),
            EntryFieldType::Image => MediaPicker::make($name, $field['label']),
            EntryFieldType::File => MediaPicker::file($name, $field['label']),
            EntryFieldType::Relationship => $this->relationship($name, $field),
        };

        $default = $field['default'];

        return $component
            ->label($field['label'])
            ->helperText($field['help'])
            ->hint($field['public'] ? null : 'Private')
            ->hintIcon($field['public'] ? null : 'heroicon-o-lock-closed', $field['public'] ? null : 'Never shown on the website')
            ->required($field['required'] && $type !== EntryFieldType::Boolean)
            ->default($type === EntryFieldType::Money && $default !== null ? EntryFields::toMajorUnits($default, $field['currency']) : $default);
    }

    /**
     * Staff choose from everything in the other collection.
     *
     * @param  array<string, mixed>  $field
     */
    private function relationship(string $name, array $field): Select
    {
        $links = app(Relationships::class);
        // Links to things that are gone stay in the list, so saving does not fail on them.
        $label = fn (mixed $id): string => $links->titles($field, [(int) $id])[(int) $id] ?? 'No longer available';

        return Select::make($name)
            ->multiple($field['max'] > 1)
            ->maxItems($field['max'] > 1 ? $field['max'] : null)
            ->searchable()
            ->options(fn () => $links->choices($field, null, staff: true, limit: 50))
            ->getSearchResultsUsing(fn (string $search) => $links->choices($field, null, staff: true, search: $search, limit: 50))
            ->getOptionLabelUsing($label)
            ->getOptionLabelsUsing(fn (array $values) => array_combine($values, array_map($label, $values)));
    }

    /**
     * @param  array<string, mixed>  $values  As stored.
     * @return array<string, mixed>
     */
    public function toForm(ContentCollection $collection, array $values): array
    {
        $values = app(EntryFields::class)->resolve($collection->fields(), $values);

        foreach ($collection->fields() as $field) {
            $value = $values[$field['key']];

            if ($value === null) {
                continue;
            }

            $values[$field['key']] = match (EntryFieldType::from($field['type'])) {
                EntryFieldType::Money => EntryFields::toMajorUnits((int) $value, $field['currency']),
                EntryFieldType::DateTime => Carbon::parse($value)->utc()->format('Y-m-d H:i:s'),
                EntryFieldType::Relationship => $field['max'] > 1 ? $value : ($value[0] ?? null),
                default => $value,
            };
        }

        return $values;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function toInput(?int $collectionId, array $data): array
    {
        $collection = ContentCollection::query()->with('schema')->find($collectionId);
        $values = [];

        foreach ($collection?->fields() ?? [] as $field) {
            $value = $data[$field['key']] ?? null;
            $type = EntryFieldType::from($field['type']);

            if ($value === '' || $value === null) {
                $values[$field['key']] = null;

                continue;
            }

            $values[$field['key']] = match ($type) {
                EntryFieldType::RichText => $this->normalizer->normalize($value),
                EntryFieldType::Number => is_numeric($value) ? $value + 0 : $value,
                EntryFieldType::Money => EntryFields::toMinorUnits($value, $field['currency']) ?? $value,
                EntryFieldType::Boolean => (bool) $value,
                EntryFieldType::DateTime => Carbon::parse($value, 'UTC')->format('Y-m-d\TH:i:s\Z'),
                EntryFieldType::Image, EntryFieldType::File => is_numeric($value) ? (int) $value : $value,
                EntryFieldType::Relationship => array_map(fn ($id) => is_numeric($id) ? (int) $id : $id, array_values((array) $value)) ?: null,
                default => $value,
            };
        }

        return $values;
    }
}
