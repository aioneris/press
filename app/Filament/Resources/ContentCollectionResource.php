<?php

namespace App\Filament\Resources;

use App\Enums\EntryFieldType;
use App\Filament\AdminGroups;
use App\Filament\Resources\ContentCollectionResource\AppSettingsForm;
use App\Filament\Resources\ContentCollectionResource\Pages;
use App\Models\ContentCollection;
use App\Services\Collections\EntryFields;
use App\Support\Features;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;

/**
 * Collections: kinds of structured content with their own fields. Writing
 * entries is EntryResource.
 */
class ContentCollectionResource extends Resource
{
    protected static ?string $model = ContentCollection::class;

    protected static ?string $slug = 'collections';

    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::WRITE;

    // After the collections themselves.
    protected static ?int $navigationSort = 90;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected static ?string $navigationLabel = 'Manage collections';

    protected static ?string $modelLabel = 'collection';

    protected static ?string $recordTitleAttribute = 'name';

    public static function canAccess(): bool
    {
        return Features::module('collections') && parent::canAccess();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->columns(1)->schema([
            Section::make('Collection')
                ->icon('heroicon-o-rectangle-stack')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    Radio::make('kind')
                        ->label('What it holds')
                        ->options([
                            ContentCollection::KIND_CONTENT => 'Published content',
                            ContentCollection::KIND_RECORD => 'App records',
                        ])
                        ->descriptions([
                            ContentCollection::KIND_CONTENT => 'Things on your website, such as jobs or properties. Drafts, review and pages of their own.',
                            ContentCollection::KIND_RECORD => 'Things members send in, such as applications or bookings. Seen only by the people you choose.',
                        ])
                        ->default(ContentCollection::KIND_CONTENT)
                        ->columnSpanFull()
                        ->live()
                        ->visible(fn (string $operation) => Features::apps() || $operation === 'edit')
                        ->disabled(fn (string $operation) => $operation === 'edit')
                        ->helperText(fn (string $operation) => $operation === 'edit' ? null : 'Cannot change once saved.'),
                    TextInput::make('name')->required()->maxLength(80)->placeholder('Properties'),
                    TextInput::make('singular')->label('Name for one entry')->required()->maxLength(80)->placeholder('Property'),
                    TextInput::make('path')
                        ->label('Address')
                        ->prefix(url('/').'/')
                        ->maxLength(120)
                        ->placeholder('properties')
                        ->helperText('Each entry gets a page under this address. Leave empty if entries only appear in lists.')
                        ->visible(fn (Get $get) => $get('kind') !== ContentCollection::KIND_RECORD),
                    TextInput::make('description')->label('Note for editors')->maxLength(255),
                ]),
            Section::make('Fields')
                ->icon('heroicon-o-list-bullet')
                ->description(fn (Get $get) => $get('kind') === ContentCollection::KIND_RECORD
                    ? 'What you need to know about each one.'
                    : 'Every entry already has a title, summary and featured image. Add what else you need to know about each one.')
                ->schema([self::fields()]),
            ...AppSettingsForm::sections(),
        ]);
    }

    private static function fields(): Repeater
    {
        $is = fn (EntryFieldType ...$types) => fn (Get $get): bool => in_array(EntryFieldType::tryFrom((string) $get('type')), $types, true);
        $can = fn (string $what) => fn (Get $get): bool => (bool) $get('public') && (bool) EntryFieldType::tryFrom((string) $get('type'))?->{$what}();

        return Repeater::make('fields')
            ->hiddenLabel()
            ->addActionLabel('Add field')
            ->defaultItems(0)
            ->maxItems(EntryFields::MAX_FIELDS)
            ->reorderableWithButtons()
            ->collapsible()
            ->collapsed(fn (string $operation) => $operation === 'edit')
            ->itemLabel(fn (array $state): string => filled($state['label'] ?? null)
                ? $state['label'].' · '.(EntryFieldType::tryFrom((string) ($state['type'] ?? ''))?->label() ?? '')
                : 'New field')
            ->schema([
                Hidden::make('key'),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('label')->label('Name')->required()->maxLength(80)->placeholder('Price')->live(onBlur: true)
                        ->helperText(fn (Get $get) => filled($get('key')) ? new HtmlString('In the entry page layout: <code>{{'.e($get('key')).'}}</code>') : null),
                    Select::make('type')
                        ->label('Kind')
                        ->options(EntryFieldType::options())
                        ->default(EntryFieldType::Text->value)
                        ->selectablePlaceholder(false)
                        ->required()
                        ->live()
                        ->afterStateUpdated(fn (Set $set) => $set('default', null))
                        ->disableOptionWhen(fn (string $value, Get $get) => $value === EntryFieldType::Relationship->value && ! Features::apps() && $get('type') !== $value)
                        ->disabled(fn (Get $get) => filled($get('key')))
                        ->dehydrated()
                        ->helperText(fn (Get $get) => filled($get('key')) ? 'Cannot change once saved.' : null),
                ]),
                Repeater::make('options')
                    ->label('Choices')
                    ->schema([Hidden::make('value'), TextInput::make('label')->hiddenLabel()->required()->maxLength(80)])
                    ->defaultItems(1)
                    ->maxItems(EntryFields::MAX_OPTIONS)
                    ->reorderableWithButtons()
                    ->grid(['default' => 1, 'md' => 2])
                    ->addActionLabel('Add choice')
                    ->visible($is(EntryFieldType::Choice)),
                AppSettingsForm::link()->visible($is(EntryFieldType::Relationship)),
                Grid::make(['default' => 1, 'md' => 2])->schema([
                    TextInput::make('currency')->label('Currency')->default('USD')->required()->length(3)
                        ->dehydrateStateUsing(fn (?string $state) => strtoupper((string) $state))
                        ->helperText('Three letters, such as USD, EUR or NGN.')
                        ->visible($is(EntryFieldType::Money)),
                    TextInput::make('help')->label('Hint for editors')->maxLength(255),
                    TextInput::make('default')->label('Starts as')->maxLength(5000)
                        ->helperText('For new entries, and for existing ones without a value.')
                        ->visible($is(EntryFieldType::Text, EntryFieldType::Number, EntryFieldType::Money)),
                    Select::make('default')->label('Starts as')->placeholder('Nothing')
                        ->options(fn (Get $get) => array_column(array_filter((array) $get('options'), fn ($option) => filled($option['value'] ?? null)), 'label', 'value'))
                        ->helperText('For new entries, and for existing ones without a choice. Save new choices first.')
                        ->visible($is(EntryFieldType::Choice)),
                    Select::make('default')->label('Starts as')->placeholder('No')->options(['1' => 'Yes'])->visible($is(EntryFieldType::Boolean)),
                ]),
                Grid::make(['default' => 1, 'sm' => 2, 'lg' => 5])->schema([
                    Toggle::make('required')->visible(fn (Get $get) => $get('type') !== EntryFieldType::Boolean->value),
                    Toggle::make('public')->label('Shown on the website')->default(true)->live(),
                    Toggle::make('searchable')->label('Found by search')->visible($can('searchable')),
                    Toggle::make('filterable')->label('Can filter lists')->visible($can('filterable')),
                    Toggle::make('sortable')->label('Can sort lists')->visible($can('sortable')),
                ]),
                AppSettingsForm::fieldRules(),
            ]);
    }

    /**
     * Form state as Collections::create() and update() take it.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function toInput(array $data): array
    {
        $data['fields'] = array_values(array_map(function (array $field): array {
            foreach (['see', 'change'] as $rules) {
                $field[$rules] = array_values((array) ($field[$rules] ?? []));
            }

            if (isset($field['options'])) {
                $field['options'] = array_values((array) $field['options']);
            }

            if (($field['type'] ?? null) === EntryFieldType::Money->value && filled($field['default'] ?? null) && EntryFields::isCurrency((string) ($field['currency'] ?? ''))) {
                $field['default'] = EntryFields::toMinorUnits($field['default'], (string) $field['currency']) ?? $field['default'];
            }

            return $field;
        }, (array) ($data['fields'] ?? [])));

        if (is_array($data['app'] ?? null)) {
            $data['app'] = AppSettingsForm::toInput($data['app']);
        }

        return $data;
    }

    /**
     * Saved fields as the form shows them: money in whole units, and yes as a choice.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<array<string, mixed>>
     */
    public static function toForm(array $fields): array
    {
        return array_map(function (array $field): array {
            if ($field['type'] === EntryFieldType::Money->value && $field['default'] !== null) {
                $field['default'] = EntryFields::toMajorUnits((int) $field['default'], $field['currency']);
            } elseif ($field['type'] === EntryFieldType::Boolean->value) {
                $field['default'] = $field['default'] ? '1' : null;
            }

            return $field;
        }, $fields);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->modifyQueryUsing(fn ($query) => $query->withCount(['entries', 'records'])->with('schema'))
            ->defaultSort('name')
            ->columns([
                TextColumn::make('name')->searchable()->sortable()->weight('semibold')
                    ->description(fn (ContentCollection $record) => match (true) {
                        $record->holdsRecords() => 'App records',
                        $record->path === null => 'No pages of its own',
                        default => '/'.$record->path,
                    }),
                TextColumn::make('fields_count')->label('Fields')->state(fn (ContentCollection $record) => count($record->fields())),
                TextColumn::make('items_count')->label('Entries')->state(fn (ContentCollection $record) => $record->holdsRecords() ? $record->getAttribute('records_count') : $record->getAttribute('entries_count')),
                TextColumn::make('updated_at')->label('Changed')->since()->sortable(),
            ])
            ->recordActions([
                Action::make('entries')
                    ->label(fn (ContentCollection $record) => $record->holdsRecords() ? 'Records' : 'Entries')
                    ->icon('heroicon-o-rectangle-stack')
                    ->color('gray')
                    ->url(fn (ContentCollection $record) => EntryResource::listUrl($record)),
                EditAction::make(),
            ])
            ->emptyStateIcon('heroicon-o-rectangle-stack')
            ->emptyStateHeading('No collections yet')
            ->emptyStateDescription('A collection holds one kind of thing, such as properties, jobs or courses, with the fields you choose.');
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListCollections::route('/'),
            'create' => Pages\CreateCollection::route('/create'),
            'edit' => Pages\EditCollection::route('/{record}/edit'),
        ];
    }
}
