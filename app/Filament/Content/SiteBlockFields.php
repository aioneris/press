<?php

namespace App\Filament\Content;

use App\Blocks\BlockType;
use App\Blocks\Icons;
use App\Blocks\Types\AnnouncementBlock;
use App\Blocks\Types\PostListBlock;
use App\Filament\Resources\SubscriptionPlanResource;
use App\Models\Category;
use App\Models\Post;
use App\Models\SubscriptionPlan;
use App\Services\Design\DesignDocument;
use App\Support\Features;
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

    private function note(string $text): Text
    {
        return Text::make($text)->color('gray');
    }
}
