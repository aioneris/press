<?php

namespace App\Filament\Resources\ContentCollectionResource;

use App\Models\ContentCollection;
use App\Services\Apps\AccessRules;
use App\Services\Apps\AppSettings;
use App\Services\Collections\EntryFields;
use App\Support\Features;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;

/**
 * The part of the collection form about the website's app: who may see,
 * add and change items, statuses, and links between collections. Shown
 * while apps are on.
 */
final class AppSettingsForm
{
    /**
     * @return list<Section>
     */
    public static function sections(): array
    {
        $records = fn (Get $get): bool => $get('kind') === ContentCollection::KIND_RECORD;
        $rules = fn (string $name, string $label, string $use, string $help): Select => Select::make("app.access.{$name}")
            ->label($label)
            ->multiple()
            ->placeholder('Staff only')
            ->options(fn (Get $get, ?ContentCollection $record) => AccessRules::options((string) $get('kind'), $record?->fields() ?? [], $use))
            ->helperText($help);

        return [
            Section::make('Who can do what')
                ->icon('heroicon-o-lock-closed')
                ->description('Any one of the rules you choose is enough. Staff always work in the admin panel, with their own permissions.')
                ->visible(fn () => Features::apps())
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    $rules('view', 'Who can see one', 'view', 'A list, a search or a count only ever includes what the person can see.')->visible($records),
                    $rules('create', 'Who can add one', 'create', 'On your website, with an App form block.'),
                    $rules('update', 'Who can change one', 'change', 'New rules for a field you just added appear after you save.'),
                    $rules('delete', 'Who can delete one', 'change', 'For published content this takes it off the website; an editor can restore it.'),
                    Select::make('app.on_account_delete')
                        ->label('When a member closes their account')
                        ->options(['delete' => 'Delete what they made', 'keep' => 'Keep it, without their name'])
                        ->default(fn (Get $get) => $get('kind') === ContentCollection::KIND_RECORD ? 'delete' : 'keep')
                        ->placeholder(fn (Get $get) => $get('kind') === ContentCollection::KIND_RECORD ? 'Delete what they made' : 'Keep it, without their name'),
                    Select::make('app.title_field')
                        ->label('Name each one after')
                        ->placeholder('Its number')
                        ->options(fn (?ContentCollection $record) => array_column(AppSettings::titleFields($record?->fields() ?? []), 'label', 'key'))
                        ->helperText('New fields can be chosen after you save.')
                        ->visible($records),
                ]),
            Section::make('Statuses')
                ->icon('heroicon-o-flag')
                ->description('Steps a record goes through, such as Received, Shortlisted and Rejected. The first one is where each starts.')
                ->visible(fn (Get $get) => Features::apps() && $records($get))
                ->schema([
                    Repeater::make('app.statuses')
                        ->hiddenLabel()
                        ->schema([
                            Hidden::make('key'),
                            Grid::make(['default' => 1, 'sm' => 2])->schema([
                                TextInput::make('label')->label('Name')->required()->maxLength(60)->live(onBlur: true),
                                Toggle::make('locked')->label('Closed')->inline(false)->helperText('Members can no longer change or delete it.'),
                            ]),
                        ])
                        ->defaultItems(0)
                        ->maxItems(AppSettings::MAX_STATUSES)
                        ->reorderableWithButtons()
                        ->addActionLabel('Add status')
                        ->grid(['default' => 1, 'lg' => 2]),
                    Repeater::make('app.moves')
                        ->label('Buttons that change the status')
                        ->visible(fn (Get $get) => (array) $get('app.statuses') !== [])
                        ->schema([
                            Hidden::make('key'),
                            Grid::make(['default' => 1, 'sm' => 2])->schema([
                                TextInput::make('label')->label('Button')->required()->maxLength(60)->placeholder('Shortlist'),
                                Select::make('to')->label('New status')->required()->options(self::statuses(...)),
                                Select::make('from')->label('Shown while it is')->multiple()->placeholder('Any status')->options(self::statuses(...)),
                                Select::make('by')->label('Who can use it')->multiple()->placeholder('Staff only')
                                    ->options(fn (?ContentCollection $record) => AccessRules::options(ContentCollection::KIND_RECORD, $record?->fields() ?? [], 'change')),
                            ]),
                        ])
                        ->defaultItems(0)
                        ->maxItems(AppSettings::MAX_MOVES)
                        ->reorderableWithButtons()
                        ->collapsible()
                        ->itemLabel(fn (array $state) => $state['label'] ?? 'New button')
                        ->addActionLabel('Add button'),
                ]),
        ];
    }

    /**
     * What a relationship field links to.
     */
    public static function link(): Grid
    {
        return Grid::make(['default' => 1, 'md' => 3])->schema([
            Select::make('target')
                ->label('Links to')
                ->required()
                ->options(fn (Get $get) => ContentCollection::query()
                    ->when($get('../../kind') !== ContentCollection::KIND_RECORD, fn ($query) => $query->where('kind', ContentCollection::KIND_CONTENT))
                    ->orderBy('name')->pluck('name', 'key')->all())
                ->disabled(fn (Get $get) => filled($get('key')))
                ->dehydrated(),
            TextInput::make('max')->label('How many at most')->numeric()->integer()->minValue(1)->maxValue(EntryFields::MAX_LINKS)->default(1)->required(),
            Select::make('on_delete')
                ->label('When the other side is deleted')
                ->options(fn (Get $get) => [
                    'clear' => 'Remove the link',
                    'block' => 'Do not allow it',
                    ...(ContentCollection::query()->where('key', $get('target'))->value('kind') === ContentCollection::KIND_RECORD ? ['delete' => 'Delete this too'] : []),
                ])
                ->default('clear')
                ->selectablePlaceholder(false)
                ->required(),
            Toggle::make('once')
                ->label('One for each person')
                ->helperText('Nobody can have two with the same link, such as two applications for one job. Those already there stay.')
                ->visible(fn (Get $get) => $get('../../kind') === ContentCollection::KIND_RECORD)
                ->columnSpanFull(),
        ]);
    }

    /**
     * Rules for a single field of a record.
     */
    public static function fieldRules(): Grid
    {
        $rules = fn (string $name, string $label, string $placeholder): Select => Select::make($name)
            ->label($label)
            ->multiple()
            ->placeholder($placeholder)
            ->options(fn (?ContentCollection $record) => AccessRules::options(ContentCollection::KIND_RECORD, $record?->fields() ?? [], 'change'));

        return Grid::make(['default' => 1, 'md' => 2])
            ->visible(fn (Get $get) => Features::apps() && $get('../../kind') === ContentCollection::KIND_RECORD && (bool) $get('public'))
            ->schema([
                $rules('see', 'Only shown to', 'Everyone who can see the record'),
                $rules('change', 'Only changed by', 'Everyone who can change the record'),
            ]);
    }

    /**
     * @param  array<string, mixed>  $app
     * @return array<string, mixed>
     */
    public static function toInput(array $app): array
    {
        $list = fn (mixed $items): array => array_values((array) $items);

        return [
            'access' => array_map($list, array_intersect_key((array) ($app['access'] ?? []), array_flip(AccessRules::ABILITIES))),
            'statuses' => $list($app['statuses'] ?? []),
            'moves' => array_map(fn (array $move) => ['from' => $list($move['from'] ?? []), 'by' => $list($move['by'] ?? [])] + $move, $list($app['moves'] ?? [])),
            'title_field' => $app['title_field'] ?? null,
            'on_account_delete' => $app['on_account_delete'] ?? null,
        ];
    }

    /**
     * Statuses typed above, by key, or by name while they are new.
     *
     * @return array<string, string>
     */
    private static function statuses(Get $get): array
    {
        $options = [];

        foreach ((array) $get('../../statuses') as $status) {
            if (filled($status['label'] ?? null)) {
                $options[$status['key'] ?? null ?: $status['label']] = $status['label'];
            }
        }

        return $options;
    }
}
