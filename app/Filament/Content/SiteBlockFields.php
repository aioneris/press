<?php

namespace App\Filament\Content;

use App\Blocks\BlockControls;
use App\Blocks\BlockType;
use App\Blocks\Icons;
use App\Blocks\Types\AnnouncementBlock;
use App\Blocks\Types\PostListBlock;
use App\Filament\Resources\SubscriptionPlanResource;
use App\Models\Category;
use App\Models\ContentCollection;
use App\Models\Post;
use App\Models\ReusableSection;
use App\Models\SubscriptionPlan;
use App\Services\Apps\MemberFields;
use App\Services\Apps\RecordQuery;
use App\Services\Apps\RecordTotals;
use App\Services\Collections\EntryQuery;
use App\Services\Design\DesignDocument;
use App\Support\Features;
use Closure;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Repeater\TableColumn;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Editor fields for the business, publishing and pricing blocks. Kept out
 * of BlockForm so each stays readable; validation still lives in the block
 * types.
 */
final class SiteBlockFields
{
    public function __construct(private readonly BlockForm $form) {}

    /**
     * @return array<int, mixed>|null Null when the type is not one of these blocks.
     */
    public function for(BlockType $type): ?array
    {
        return match ($type->type()) {
            'services' => [
                ...$this->intro(),
                $this->columns(),
                Repeater::make('items')
                    ->label('Services')
                    ->schema([
                        $this->iconSelect(),
                        TextInput::make('title')->required()->maxLength(120),
                        TextInput::make('price')->maxLength(60)->placeholder('e.g. From £90'),
                        Textarea::make('description')->rows(2)->maxLength(500)->columnSpanFull(),
                        TextInput::make('link_label')->maxLength(60),
                        TextInput::make('link_url')->label('Link')->maxLength(2048)->placeholder('/contact or https://...'),
                    ])
                    ->columns(3)->minItems(1)->maxItems(12)->reorderableWithButtons()->collapsible()
                    ->itemLabel(fn (array $state) => $state['title'] ?? null)->addActionLabel('Add service'),
            ],
            'team' => [
                ...$this->intro(),
                $this->columns(),
                Repeater::make('members')
                    ->label('People')
                    ->schema([
                        MediaPicker::make('media_id', 'Photo'),
                        TextInput::make('name')->required()->maxLength(120),
                        TextInput::make('role')->maxLength(120),
                        Textarea::make('bio')->rows(2)->maxLength(600)->columnSpanFull(),
                        $this->socialRepeater('links', 4)->label('Profile links')->columnSpanFull(),
                    ])
                    ->columns(3)->minItems(1)->maxItems(48)->reorderableWithButtons()->collapsible()
                    ->itemLabel(fn (array $state) => $state['name'] ?? null)->addActionLabel('Add person'),
            ],
            'logos' => [
                $this->form->variant($type, ['row' => 'One row', 'grid' => 'Grid']),
                TextInput::make('heading')->maxLength(160)->placeholder('e.g. Trusted by'),
                Toggle::make('grayscale')->label('Show logos in grey until pointed at')->default(true),
                Repeater::make('logos')
                    ->schema([
                        MediaPicker::make('media_id', 'Logo')->required(),
                        TextInput::make('name')->required()->maxLength(120)->helperText('Read out by screen readers.'),
                        TextInput::make('url')->label('Link')->maxLength(2048)->placeholder('https://...'),
                    ])
                    ->columns(3)->minItems(1)->maxItems(30)->reorderableWithButtons()
                    ->addActionLabel('Add logo'),
            ],
            'stats' => [
                ...$this->intro(),
                Toggle::make('animate')->label('Count up when scrolled into view')->default(true)
                    ->helperText('Skipped for visitors who prefer reduced motion.'),
                Repeater::make('items')
                    ->label('Numbers')
                    ->schema([
                        TextInput::make('prefix')->maxLength(8)->placeholder('e.g. £'),
                        TextInput::make('value')->required()->numeric()->minValue(0)->step('0.01'),
                        TextInput::make('suffix')->maxLength(12)->placeholder('e.g. % or +'),
                        TextInput::make('label')->required()->maxLength(80)->columnSpan(2),
                        TextInput::make('description')->maxLength(200),
                    ])
                    ->columns(3)->minItems(1)->maxItems(8)->reorderableWithButtons()->collapsible()
                    ->itemLabel(fn (array $state) => $state['label'] ?? null)->addActionLabel('Add number'),
            ],
            'portfolio' => [
                ...$this->intro(),
                Grid::make(2)->schema([
                    $this->columns(),
                    Toggle::make('filters')->label('Show filter buttons by category')->default(true)->inline(false),
                ]),
                Repeater::make('projects')
                    ->schema([
                        MediaPicker::make('media_id')->required(),
                        TextInput::make('title')->required()->maxLength(120),
                        TextInput::make('category')->maxLength(60)->placeholder('e.g. Branding'),
                        Textarea::make('description')->rows(2)->maxLength(500)->columnSpan(2),
                        TextInput::make('link_url')->label('Link')->maxLength(2048)->placeholder('/work/project or https://...'),
                    ])
                    ->columns(3)->minItems(1)->maxItems(48)->reorderableWithButtons()->collapsible()
                    ->itemLabel(fn (array $state) => $state['title'] ?? null)->addActionLabel('Add project'),
            ],
            'contact_details' => [
                ...$this->intro(),
                $this->source('Use the contact details from the footer (Design)'),
                Grid::make(2)->schema([
                    TextInput::make('email')->label('E-mail')->email()->maxLength(254),
                    TextInput::make('phone')->tel()->maxLength(40),
                    Textarea::make('address')->rows(3)->maxLength(500)->columnSpanFull(),
                ])->visible(fn (Get $get) => $get('source') === 'custom'),
                TextInput::make('map_url')->label('Map link')->url()->maxLength(2048)->placeholder('https://maps.google.com/...')
                    ->helperText('Opens the map in a new tab; no map is loaded on the page.'),
            ],
            'opening_hours' => [
                TextInput::make('heading')->maxLength(160)->placeholder('e.g. Opening hours'),
                Repeater::make('days')
                    ->table([
                        TableColumn::make('Day'),
                        TableColumn::make('Closed')->width('6rem'),
                        TableColumn::make('Opens'),
                        TableColumn::make('Closes'),
                    ])
                    ->schema([
                        Text::make(fn (Get $get) => Str::headline((string) $get('day'))),
                        Toggle::make('closed')->live(),
                        TextInput::make('opens')->type('time')->disabled(fn (Get $get) => (bool) $get('closed'))->dehydrated(),
                        TextInput::make('closes')->type('time')->disabled(fn (Get $get) => (bool) $get('closed'))->dehydrated(),
                        Hidden::make('day'),
                    ])
                    ->default($type->defaults()['days'])
                    ->addable(false)->deletable(false)->reorderable(false),
                TextInput::make('note')->maxLength(300)->placeholder('e.g. Closed on bank holidays'),
            ],
            'social_links' => [
                $this->form->variant($type, ['icons' => 'Icons', 'buttons' => 'Buttons with names']),
                TextInput::make('heading')->maxLength(160),
                $this->source('Use the social links from the footer (Design)'),
                $this->socialRepeater('links', 12)->visible(fn (Get $get) => $get('source') === 'custom'),
            ],
            'announcement' => [
                Textarea::make('text')->required()->rows(2)->maxLength(300),
                Grid::make(3)->schema([
                    Select::make('tone')->options(array_combine(AnnouncementBlock::TONES, ['Brand colour', 'Information', 'Good news', 'Warning']))->default('brand')->selectablePlaceholder(false)->required(),
                    $this->iconSelect(),
                    Toggle::make('dismissible')->label('Visitors can close it')->default(true)->inline(false),
                    TextInput::make('link_label')->maxLength(60),
                    TextInput::make('link_url')->label('Link')->maxLength(2048)->placeholder('/offer or https://...')->columnSpan(2),
                ]),
            ],
            'post_list' => $this->postList($type),
            'collection_list' => $this->collectionList($type),
            'record_form' => $this->recordForm(),
            'record_list' => $this->recordList($type),
            'record_detail' => $this->recordDetail(),
            'record_numbers' => $this->recordNumbers(),
            'record_chart' => $this->recordChart($type),
            'entry_fields' => $this->entryFields($type),
            'breadcrumbs' => [
                TextInput::make('home_label')->label('First link')->maxLength(60)->placeholder('Home'),
                $this->note('Follows the address: a page at docs/install links back to the page at docs.'),
            ],
            'author' => [
                TextInput::make('heading')->maxLength(160)->placeholder('e.g. About the author'),
                Grid::make(3)->schema([
                    TextInput::make('name')->required()->maxLength(120),
                    TextInput::make('role')->maxLength(120),
                    MediaPicker::make('media_id', 'Photo'),
                ]),
                Textarea::make('bio')->rows(3)->maxLength(1000),
                Grid::make(2)->schema([
                    TextInput::make('link_label')->maxLength(60),
                    TextInput::make('link_url')->label('Link')->maxLength(2048)->placeholder('/about or https://...'),
                ]),
            ],
            'callout' => [
                Grid::make(2)->schema([
                    $this->form->variant($type, ['note' => 'Note', 'tip' => 'Tip', 'warning' => 'Warning', 'danger' => 'Danger'])->label('Kind'),
                    TextInput::make('title')->maxLength(160)->placeholder('Note, Tip, Warning or Danger'),
                ]),
                RichEditor::make('content')
                    ->label('Text')
                    ->json()
                    ->toolbarButtons([
                        ['bold', 'italic', 'strike', 'link', 'code'],
                        ['bulletList', 'orderedList', 'codeBlock'],
                        ['undo', 'redo'],
                    ])
                    ->fileAttachments(false)
                    ->required(),
            ],
            'table_of_contents' => [
                Grid::make(2)->schema([
                    TextInput::make('heading')->maxLength(160)->placeholder('On this page'),
                    Select::make('depth')->label('Show')->options([2 => 'Main headings', 3 => 'Main headings and subheadings'])->default(3)->selectablePlaceholder(false)->required(),
                ]),
                $this->note('Lists the headings in this page\'s Rich text blocks and updates itself.'),
            ],
            'pricing_table' => [
                ...$this->intro(),
                Select::make('plan_ids')
                    ->label('Plans')
                    ->multiple()
                    ->maxItems(6)
                    ->options(fn () => SubscriptionPlan::query()->active()->ordered()->pluck('name', 'id')->all())
                    ->helperText(new HtmlString('Leave empty to show every active plan. Prices come from <a class="underline" href="'.e(SubscriptionPlanResource::getUrl()).'">Administrative › Subscriptions › Plans</a>.')),
                Grid::make(2)->schema([
                    Select::make('interval')->label('Show prices')->options(['monthly' => 'Monthly first', 'annually' => 'Yearly first'])->default('monthly')->selectablePlaceholder(false)->required(),
                    Toggle::make('show_features')->label('List plan features')->default(true)->inline(false),
                ]),
                $this->note('Billing is turned off, so this table is hidden on the website.')->visible(fn () => ! Features::billing()),
            ],
            default => null,
        };
    }

    /**
     * @return array<int, mixed>
     */
    private function postList(BlockType $type): array
    {
        return [
            $this->form->variant($type, ['grid' => 'Cards', 'list' => 'List']),
            ...$this->intro(),
            Grid::make(2)->schema([
                Select::make('source')
                    ->label('Show')
                    ->options(array_combine(PostListBlock::SOURCES, ['Latest posts', 'Featured posts', 'Posts I choose', 'Posts in a category', 'Related posts (on blog posts)']))
                    ->default('latest')->selectablePlaceholder(false)->required()->live(),
                TextInput::make('count')->label('How many')->numeric()->minValue(1)->maxValue(PostListBlock::MAX_POSTS)->default(3)->required()
                    ->hidden(fn (Get $get) => $get('source') === 'selected'),
            ]),
            Select::make('category_id')
                ->label('Category')
                ->options(fn () => Category::query()->orderBy('name')->pluck('name', 'id')->all())
                ->searchable()
                ->visible(fn (Get $get) => $get('source') === 'category')
                ->required(fn (Get $get) => $get('source') === 'category'),
            Select::make('post_ids')
                ->label('Posts')
                ->multiple()
                ->maxItems(PostListBlock::MAX_POSTS)
                ->searchable()
                ->getSearchResultsUsing(fn (string $search) => Post::query()->live()
                    ->where('draft_title', 'like', '%'.str_replace(['%', '_'], ['\%', '\_'], $search).'%')
                    ->orderByDesc('first_published_at')->limit(20)->pluck('draft_title', 'id')->all())
                ->getOptionLabelsUsing(fn (array $values) => Post::query()->whereKey($values)->pluck('draft_title', 'id')->all())
                ->helperText('Only published, public posts appear, in the order chosen.')
                ->visible(fn (Get $get) => $get('source') === 'selected')
                ->required(fn (Get $get) => $get('source') === 'selected'),
            Toggle::make('show_more_link')->label('Link to the blog below the posts')->default(true)
                ->hidden(fn (Get $get) => $get('source') === 'related'),
            $this->note('Related posts share a category or tag with the post being read, so they only show on blog posts.')
                ->visible(fn (Get $get) => $get('source') === 'related'),
        ];
    }

    /**
     * @return list<mixed>
     */
    private function intro(): array
    {
        return [
            TextInput::make('heading')->maxLength(160),
            Textarea::make('intro')->rows(2)->maxLength(500),
        ];
    }

    private function columns(): Select
    {
        return Select::make('columns')->options([2 => '2', 3 => '3', 4 => '4'])->default(3)->selectablePlaceholder(false)->required();
    }

    private function iconSelect(): Select
    {
        return Select::make('icon')->options(array_combine(Icons::NAMES, array_map(fn ($n) => Str::headline($n), Icons::NAMES)))->searchable();
    }

    private function source(string $siteLabel): Select
    {
        return Select::make('source')
            ->label('Details')
            ->options(['site' => $siteLabel, 'custom' => 'Enter them here'])
            ->default('site')->selectablePlaceholder(false)->required()->live();
    }

    private function socialRepeater(string $name, int $max): Repeater
    {
        return Repeater::make($name)
            ->schema([
                Select::make('network')->options(DesignDocument::SOCIAL_NETWORKS)->required(),
                TextInput::make('url')->label('Address')->url()->required()->maxLength(2048)->placeholder('https://...'),
            ])
            ->columns(2)->default([])->maxItems($max)->reorderableWithButtons()->addActionLabel('Add link');
    }

    /**
     * @return list<mixed>
     */
    private function collectionList(BlockType $type): array
    {
        $collection = fn (Get $get): ?ContentCollection => filled($get('collection'))
            ? ContentCollection::query()->with('schema')->where('key', $get('collection'))->first()
            : null;
        $fields = fn (Get $get, ?string $only = null): array => array_column(
            array_filter($collection($get)?->publicFields() ?? [], fn (array $field) => $only === null || $field[$only]), 'label', 'key',
        );

        return [
            $this->form->variant($type, ['grid' => 'Cards', 'list' => 'Rows']),
            Select::make('collection')
                ->options(fn () => ContentCollection::query()->where('kind', ContentCollection::KIND_CONTENT)->orderBy('name')->pluck('name', 'key')->all())
                ->required()
                ->live()
                ->afterStateUpdated(function (Set $set): void {
                    $set('field_keys', []);
                    $set('filter_keys', []);
                    $set('sort', 'newest');
                })
                ->helperText(fn () => Features::module('collections') ? null : 'Collections are off (Site Settings), so this shows nothing on the website.'),
            ...$this->intro(),
            Select::make('field_keys')->label('Fields on each entry')->multiple()->maxItems(8)
                ->options(fn (Get $get) => $fields($get))
                ->helperText('In this order, under the title.'),
            Grid::make(['default' => 1, 'sm' => 2])->schema([
                Toggle::make('show_image')->label('Show the image')->default(true),
                Toggle::make('show_summary')->label('Show the summary')->default(true),
            ]),
            Grid::make(['default' => 1, 'sm' => 3])->schema([
                $this->columns(),
                TextInput::make('count')->label('How many')->numeric()->minValue(1)->maxValue(EntryQuery::MAX_PER_PAGE)->default(12)->required(),
                Select::make('sort')->label('Order')
                    ->options(fn (Get $get) => ($chosen = $collection($get)) ? app(EntryQuery::class)->sorts($chosen) : ['newest' => 'Newest first'])
                    ->default('newest')->selectablePlaceholder(false)->required(),
            ]),
            Select::make('filter_keys')->label('Filters visitors can use')->multiple()->maxItems(8)
                ->options(fn (Get $get) => $fields($get, 'filterable'))
                ->helperText('Only fields with “Can filter lists” turned on.'),
            Grid::make(['default' => 1, 'sm' => 3])->schema([
                Toggle::make('search')->label('Search box'),
                Toggle::make('sort_choice')->label('Let visitors sort'),
                Toggle::make('paginate')->label('More pages'),
            ]),
            TextInput::make('empty_text')->label('When there are none')->maxLength(200)->placeholder('Nothing here yet.'),
        ];
    }

    /**
     * @return list<mixed>
     */
    private function recordForm(): array
    {
        return [
            $this->appCollection('Who sees the form follows “Who can add” on the collection.', ['field_keys' => []]),
            ...$this->intro(),
            Select::make('field_keys')->label('What to ask for')->multiple()
                ->options(fn (Get $get) => $this->itemFields($get, true))
                ->helperText('In this order. Leave empty to ask for everything. Required fields are always asked for.'),
            Grid::make(['default' => 1, 'sm' => 2])->schema([
                TextInput::make('submit_label')->label('Button')->maxLength(60)->placeholder('Send'),
                TextInput::make('next_url')->label('Page to open afterwards')->maxLength(500)->placeholder('/my-applications')
                    ->regex(BlockControls::PAGE_PATTERN)->validationMessages(['regex' => 'Use an address on this website, such as /my-applications.'])
                    ->helperText('Leave empty to stay on the page.'),
            ]),
            Textarea::make('success_message')->label('Thank-you message')->rows(2)->maxLength(500),
            $this->note('In a collection\'s entry page layout, the form is about the entry shown: an application made on a job\'s page is linked to that job.'),
        ];
    }

    /**
     * @return list<mixed>
     */
    private function recordList(BlockType $type): array
    {
        $chosen = fn (Get $get): ?ContentCollection => $this->chosen($get);
        $records = fn (Get $get): bool => (bool) $chosen($get)?->holdsRecords();

        return [
            $this->form->variant($type, ['cards' => 'Cards', 'table' => 'Table']),
            $this->appCollection('Nobody ever sees more than the collection\'s access rules allow.', ['field_keys' => [], 'filter_keys' => [], 'status' => null, 'sort' => 'newest']),
            ...$this->intro(),
            Grid::make(['default' => 1, 'sm' => 2])->schema([
                Select::make('scope')->label('Show')->default('mine')->selectablePlaceholder(false)->required()
                    ->options(['mine' => 'Only their own', 'all' => 'Everything they may see'])->visible($records),
                Select::make('status')->label('Only with the status')->placeholder('Any')->visible($records)
                    ->options(fn (Get $get) => array_column($chosen($get)?->app()['statuses'] ?? [], 'label', 'key')),
            ]),
            Select::make('field_keys')->label('Fields on each item')->multiple()->maxItems(8)
                ->options(fn (Get $get) => $this->itemFields($get))
                ->helperText('In this order. Fields a person may not see are left out for them.'),
            TextInput::make('detail_url')->label('Page that opens an item')->maxLength(500)->placeholder('This page')
                ->regex(BlockControls::PAGE_PATTERN)->validationMessages(['regex' => 'Use an address on this website, such as /my-applications.'])
                ->helperText('The page with an App item block for this collection. Leave empty when it is on this page.'),
            Grid::make(['default' => 1, 'sm' => 3])->schema([
                Toggle::make('show_status')->label('Show the status')->default(true),
                Toggle::make('show_date')->label('Show the date')->default(true),
                Toggle::make('paginate')->label('More pages')->default(true),
                Toggle::make('search')->label('Search box'),
                Toggle::make('status_filter')->label('Filter by status')->visible($records),
                Toggle::make('sort_choice')->label('Let people sort')->visible($records),
            ]),
            Select::make('filter_keys')->label('Other filters')->multiple()->maxItems(8)->visible($records)
                ->options(fn (Get $get) => array_column(array_filter($chosen($get)?->publicFields() ?? [], fn (array $field) => $field['filterable']), 'label', 'key'))
                ->helperText('Only fields with “Can filter lists” turned on.'),
            Grid::make(['default' => 1, 'sm' => 2])->schema([
                TextInput::make('count')->label('How many')->numeric()->minValue(1)->maxValue(EntryQuery::MAX_PER_PAGE)->default(12)->required(),
                Select::make('sort')->label('Order')->default('newest')->selectablePlaceholder(false)->required()
                    ->options(fn (Get $get) => ($collection = $chosen($get))?->holdsRecords() ? app(RecordQuery::class)->sorts($collection) : ['newest' => 'Newest first', 'oldest' => 'Oldest first']),
            ]),
            TextInput::make('empty_text')->label('When there are none')->maxLength(200)->placeholder('Nothing here yet.'),
            Toggle::make('linked')->label('Only what is linked to the entry shown')->visible($records)
                ->helperText('For a collection\'s entry page layout, such as the applications for one job.'),
        ];
    }

    /**
     * @return list<mixed>
     */
    private function recordDetail(): array
    {
        return [
            $this->appCollection('Shows nothing until an item is opened from an App list.', ['field_keys' => []]),
            TextInput::make('heading')->maxLength(160),
            Select::make('field_keys')->label('Fields')->multiple()
                ->options(fn (Get $get) => $this->itemFields($get))
                ->helperText('Leave empty to show every field the person may see.'),
            Grid::make(['default' => 1, 'sm' => 2])->schema([
                Toggle::make('allow_edit')->label('Can be changed here')->default(true)->helperText('By people the collection lets change it.'),
                Toggle::make('allow_delete')->label('Can be deleted here')->default(true)->helperText('By people the collection lets delete it.'),
            ]),
        ];
    }

    /**
     * @return list<mixed>
     */
    private function recordNumbers(): array
    {
        $chosen = fn (Get $get): ?ContentCollection => $this->chosen($get, '../../collection');

        return [
            $this->appCollection('Each person\'s numbers count only the records they may see.', [], true),
            ...$this->intro(),
            Repeater::make('items')
                ->label('Numbers')
                ->schema([
                    TextInput::make('label')->required()->maxLength(80)->placeholder('e.g. New this month')->columnSpanFull(),
                    ...$this->measure($chosen),
                    Select::make('period')->label('Only from')->placeholder('Any time')->live()
                        ->options(array_combine(RecordTotals::PERIODS, ['Today', 'This week', 'This month', 'This year'])),
                    Select::make('date')->label('Going by')->default(RecordTotals::MADE)->selectablePlaceholder(false)->required()
                        ->options(fn (Get $get) => ($collection = $chosen($get)) === null ? [RecordTotals::MADE => 'When it was made'] : RecordTotals::dateOptions($collection))
                        ->visible(fn (Get $get) => filled($get('period'))),
                ])
                ->columns(['default' => 1, 'sm' => 2])->minItems(1)->maxItems(8)->reorderableWithButtons()->collapsible()
                ->itemLabel(fn (array $state) => $state['label'] ?? null)->addActionLabel('Add number'),
            ...$this->totalsOf(),
        ];
    }

    /**
     * @return list<mixed>
     */
    private function recordChart(BlockType $type): array
    {
        $chosen = fn (Get $get): ?ContentCollection => $this->chosen($get);
        $dates = fn (Get $get): bool => ($collection = $chosen($get)) === null || isset(RecordTotals::dateOptions($collection)[$get('group')]);

        return [
            $this->form->variant($type, ['bars' => 'Bars', 'line' => 'Line (for dates)', 'table' => 'Table only']),
            $this->appCollection('Each person\'s chart counts only the records they may see.', ['field' => null, 'status' => null, 'group' => RecordTotals::MADE], true),
            ...$this->intro(),
            Grid::make(['default' => 1, 'sm' => 2])->schema([
                ...$this->measure($chosen),
                Select::make('group')->label('For each')->default(RecordTotals::MADE)->selectablePlaceholder(false)->required()->live()
                    ->options(fn (Get $get) => ($collection = $chosen($get)) === null ? [RecordTotals::MADE => 'When it was made'] : RecordTotals::groupOptions($collection)),
            ]),
            Grid::make(['default' => 1, 'sm' => 3])->schema([
                Select::make('unit')->label('One bar for each')->default('month')->selectablePlaceholder(false)->required()
                    ->options(array_combine(RecordTotals::UNITS, ['Day', 'Week', 'Month', 'Year'])),
                TextInput::make('steps')->label('How many')->numeric()->integer()->minValue(2)->maxValue(RecordTotals::MAX_STEPS)->default(12)->required(),
                Select::make('direction')->label('Going')->default('past')->selectablePlaceholder(false)->required()
                    ->options(['past' => 'Back from today', 'coming' => 'Ahead from today']),
            ])->visible($dates),
            Toggle::make('download')->label('Let people download the numbers')->helperText('As a CSV file for a spreadsheet, with the same numbers as the chart.'),
            TextInput::make('empty_text')->label('When there are none')->maxLength(200)->placeholder('Nothing here yet.'),
            ...$this->totalsOf(),
        ];
    }

    /**
     * What to count or add up.
     *
     * @param  Closure(Get): ?ContentCollection  $chosen
     * @return list<mixed>
     */
    private function measure(Closure $chosen): array
    {
        return [
            Select::make('measure')->label('Show')->default('count')->selectablePlaceholder(false)->required()->live()->options(RecordTotals::measures()),
            Select::make('field')->label('Of the field')
                ->options(fn (Get $get) => ($collection = $chosen($get)) === null ? [] : array_column(RecordTotals::numberFields($collection), 'label', 'key'))
                ->helperText('Number and money fields shown on the website.')
                ->visible(fn (Get $get) => $get('measure') !== 'count')->required(fn (Get $get) => $get('measure') !== 'count'),
            Select::make('status')->label('Only with the status')->placeholder('Any')
                ->options(fn (Get $get) => array_column($chosen($get)?->app()['statuses'] ?? [], 'label', 'key')),
        ];
    }

    /**
     * Which records numbers and charts are about.
     *
     * @return list<mixed>
     */
    private function totalsOf(): array
    {
        return [
            Select::make('scope')->label('Count')->default('all')->selectablePlaceholder(false)->required()
                ->options(['all' => 'Everything they may see', 'mine' => 'Only their own']),
            Toggle::make('linked')->label('Only what is linked to the entry shown')
                ->helperText('For a collection\'s entry page layout, such as the applications for one job.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $resets  This block's settings that belong to a collection, and what they go back to when another one is picked.
     */
    private function appCollection(string $help, array $resets, bool $recordsOnly = false): Select
    {
        return Select::make('collection')
            ->options(fn () => ContentCollection::query()->when($recordsOnly, fn ($query) => $query->where('kind', ContentCollection::KIND_RECORD))->orderBy('name')->pluck('name', 'key')->all())
            ->required()
            ->live()
            ->afterStateUpdated(function (Get $get, Set $set) use ($resets): void {
                foreach ($resets as $setting => $value) {
                    $set($setting, $value);
                }

                foreach (array_keys((array) $get('items')) as $item) {
                    $set("items.{$item}.field", null);
                    $set("items.{$item}.status", null);
                    $set("items.{$item}.date", RecordTotals::MADE);
                }
            })
            ->helperText(fn () => Features::apps() ? $help : 'Apps are off (Site Settings), so this shows nothing on the website.');
    }

    private function chosen(Get $get, string $path = 'collection'): ?ContentCollection
    {
        return filled($get($path)) ? ContentCollection::query()->with('schema')->where('key', $get($path))->first() : null;
    }

    /**
     * @param  bool  $builtIn  Also the title, summary and picture of an entry.
     * @return array<string, string>
     */
    private function itemFields(Get $get, bool $builtIn = false): array
    {
        $collection = $this->chosen($get);

        return $collection === null ? [] : [
            ...($builtIn && ! $collection->holdsRecords() ? array_column(MemberFields::builtIn($collection), 'label', 'key') : []),
            ...array_column($collection->publicFields(), 'label', 'key'),
        ];
    }

    /**
     * @return list<mixed>
     */
    private function entryFields(BlockType $type): array
    {
        return [
            $this->form->variant($type, ['details' => 'Names and values', 'content' => 'Values only, full width']),
            TextInput::make('heading')->maxLength(160),
            Select::make('field_keys')
                ->label('Fields')
                ->multiple()
                ->options(fn (?Model $record) => $this->layoutFields($record))
                ->helperText('Leave empty to show every field visitors may see.'),
            $this->note('Only for a collection\'s entry page layout. There, any text in other blocks can also use {{title}}, {{summary}} or a field such as {{price}}, with {{price|Ask us}} for when it is empty.'),
        ];
    }

    /**
     * Fields to choose from: those of the collection this layout belongs to,
     * or of every collection elsewhere.
     *
     * @return array<string, string>
     */
    private function layoutFields(?Model $record): array
    {
        $collections = ContentCollection::query()->with('schema')->orderBy('name')->get();
        $own = $record instanceof ReusableSection ? $collections->where('layout_section_id', $record->getKey()) : collect();
        $options = ['image' => 'Featured image', 'summary' => 'Summary'];

        foreach ($own->isNotEmpty() ? $own : $collections as $collection) {
            foreach ($collection->publicFields() as $key => $field) {
                $options[$key] ??= $own->isNotEmpty() ? $field['label'] : "{$field['label']} ({$collection->name})";
            }
        }

        return $options;
    }

    private function note(string $text): Text
    {
        return Text::make($text)->color('gray');
    }
}
