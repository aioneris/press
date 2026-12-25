<?php

namespace App\Filament\Content;

use App\Blocks\BlockControls;
use App\Blocks\BlockRegistry;
use App\Blocks\BlockType;
use App\Blocks\Icons;
use App\Blocks\RichText\RichTextNormalizer;
use App\Blocks\Types\HeroBlock;
use App\Filament\Resources\FormResource;
use App\Filament\Resources\ReusableSectionResource;
use App\Models\Form;
use App\Models\ReusableSection;
use App\Services\Apps\BlockAudience;
use App\Services\Content\ReusableSections;
use App\Support\Features;
use Filament\Actions\Action;
use Filament\Forms\Components\Builder;
use Filament\Forms\Components\Builder\Block;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * The page builder: one Filament Builder block per registered block type,
 * plus the conversion between the builder's state and the stored block
 * format. Validation stays in BlockRegistry; the form only offers the
 * choices the registry accepts.
 */
final class BlockForm
{
    private const ID_FIELD = '_id';

    private const SETTING_LABELS = [
        'anchor' => 'HTML ID',
        'css_class' => 'CSS classes',
        'alignment' => 'Alignment',
        'background' => 'Background',
        'text_color' => 'Text colour',
        'padding' => 'Spacing',
        'width' => 'Width',
        'visibility' => 'Show on',
    ];

    private const OPTION_LABELS = [
        'visibility' => ['all' => 'All devices', 'desktop' => 'Desktop only', 'mobile' => 'Mobile only', 'hidden' => 'Hidden'],
        'padding' => ['none' => 'None', 'sm' => 'Small', 'md' => 'Medium', 'lg' => 'Large', 'xl' => 'Extra large'],
    ];

    /** Repeaters whose keys must become a plain list before saving. */
    private const LISTS = ['buttons', 'items', 'images', 'files', 'members', 'logos', 'projects', 'days', 'links'];

    /** Form path => stored path, filled by fromForm() for error mapping. */
    private array $paths = [];

    /** Block identifiers already seen in the save being converted (see fromForm()). */
    private array $seenIds = [];

    private int $nesting = 0;

    public function __construct(
        private readonly BlockRegistry $registry,
        private readonly RichTextNormalizer $normalizer,
    ) {}

    public static function builder(string $name = 'blocks'): Builder
    {
        return app(self::class)->makeBuilder($name, nested: false);
    }

    public function makeBuilder(string $name, bool $nested): Builder
    {
        $blocks = [];

        foreach ($this->registry->all() as $type) {
            if ($nested && $type->topLevelOnly()) {
                continue;
            }

            $blocks[] = Block::make($type->type())
                ->label(fn (?array $state) => $this->summary($type, $state))
                ->icon($type->icon())
                // Not offered under "Add block", but still known to pages that have one.
                ->maxItems($this->offered($type->type()) ? null : 0)
                ->schema([
                    Hidden::make(self::ID_FIELD),
                    ...$this->fields($type),
                    $this->settings($type),
                ]);
        }

        return Builder::make($name)
            ->label($nested ? 'Blocks in this column' : 'Content blocks')
            ->blocks($blocks)
            ->extraItemActions($nested ? [] : [$this->detachSectionAction()])
            ->blockPickerColumns(2)
            ->blockNumbers(false)
            ->collapsible()
            ->cloneable()
            ->reorderableWithButtons()
            ->addActionLabel('Add block')
            ->columnSpanFull();
    }

    /**
     * Whether "Add block" offers the block. Blocks of apps and of collections
     * are offered only once those are switched on (publishing first), so a
     * publication's list holds what it can use.
     */
    private function offered(string $type): bool
    {
        return match (true) {
            str_starts_with($type, 'record_') => Features::apps(),
            in_array($type, ['collection_list', 'entry_fields'], true) => Features::module('collections'),
            default => true,
        };
    }

    /**
     * Replaces a Reusable section block with a copy of the section's blocks,
     * which can then be changed on this page alone.
     */
    private function detachSectionAction(): Action
    {
        return Action::make('detachSection')
            ->label('Detach into a local copy')
            ->icon('heroicon-o-scissors')
            ->color('gray')
            ->visible(fn (array $arguments, Builder $component): bool => ($component->getRawState()[$arguments['item']]['type'] ?? null) === 'reusable_section')
            ->requiresConfirmation()
            ->modalHeading('Detach this section?')
            ->modalDescription('Its blocks are copied here. Later changes to the reusable section no longer reach this page.')
            ->modalSubmitActionLabel('Detach')
            ->action(function (array $arguments, Builder $component): void {
                $state = (array) $component->getRawState();
                $item = $state[$arguments['item']] ?? null;
                $section = ReusableSection::query()->with(['draftVersion', 'publishedVersion'])->find((int) ($item['data']['section_id'] ?? 0));

                if ($section === null) {
                    return;
                }

                $copy = $this->toForm(app(ReusableSections::class)->detachedBlocks($section));
                $next = [];

                foreach ($state as $key => $value) {
                    $key === $arguments['item'] ? $next += $copy : $next[$key] = $value;
                }

                $component->rawState($next);
                $component->callAfterStateUpdated();
            });
    }

    /**
     * Stored blocks => builder state.
     *
     * @param  array<int, mixed>  $blocks
     * @return array<string, array{type: string, data: array<string, mixed>}> Keyed by builder item UUID.
     */
    public function toForm(array $blocks): array
    {
        $state = [];

        foreach ($this->registry->upgrade($blocks) as $block) {
            if (! is_array($block) || ! $this->registry->has((string) ($block['type'] ?? ''))) {
                continue;
            }

            $data = is_array($block['data'] ?? null) ? $block['data'] : [];

            if ($block['type'] === 'section') {
                $data['columns'] = array_map(fn ($column) => ['blocks' => $this->toForm($column['blocks'] ?? [])], $data['columns'] ?? []);
            }

            $state[(string) Str::uuid()] = [
                'type' => (string) $block['type'],
                'data' => [
                    ...$data,
                    self::ID_FIELD => $block['id'] ?? null,
                    'settings' => is_array($block['settings'] ?? null) ? $block['settings'] : [],
                ],
            ];
        }

        return $state;
    }

    /**
     * Builder state => blocks for ContentDraftService.
     *
     * @param  array<array-key, mixed>  $state
     * @return list<array<string, mixed>>
     */
    public function fromForm(mixed $state, string $formPath = 'data.blocks', string $storedPath = 'blocks'): array
    {
        if ($this->nesting === 0) {
            $this->seenIds = [];
        }

        $this->nesting++;

        try {
            return $this->convert($state, $formPath, $storedPath);
        } finally {
            $this->nesting--;
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function convert(mixed $state, string $formPath, string $storedPath): array
    {
        $blocks = [];

        foreach ((array) $state as $key => $item) {
            if (! is_array($item) || ! is_string($item['type'] ?? null)) {
                continue;
            }

            $index = count($blocks);
            $this->paths["{$storedPath}.{$index}.data"] = "{$formPath}.{$key}.data";
            $this->paths["{$storedPath}.{$index}.settings"] = "{$formPath}.{$key}.data.settings";

            $data = is_array($item['data'] ?? null) ? $item['data'] : [];
            $id = $data[self::ID_FIELD] ?? null;

            // A cloned block arrives with the original's identifier: give it a new one.
            if (filled($id) && isset($this->seenIds[$id])) {
                $id = null;
            } elseif (filled($id)) {
                $this->seenIds[$id] = true;
            }

            $settings = array_filter((array) ($data['settings'] ?? []), fn ($value) => $value !== null && $value !== '');
            unset($data[self::ID_FIELD], $data['settings']);

            $data = $this->clean($item['type'], $data, "{$formPath}.{$key}.data", "{$storedPath}.{$index}.data");

            $blocks[] = array_filter([
                'id' => filled($id) ? $id : null,
                'type' => $item['type'],
                'data' => $data,
                'settings' => $settings,
            ], fn ($value) => $value !== null);
        }

        return $blocks;
    }

    /**
     * Translate validation errors from the stored block format to form
     * field paths. Errors without a matching field keep their key.
     *
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, array<int, string>>
     */
    public function mapErrors(array $errors): array
    {
        $paths = $this->paths;
        uksort($paths, fn ($a, $b) => strlen($b) <=> strlen($a));
        $mapped = [];

        foreach ($errors as $key => $messages) {
            $target = $key;

            foreach ($paths as $stored => $form) {
                if ($key === $stored || str_starts_with($key, "{$stored}.")) {
                    $target = $form.substr($key, strlen($stored));
                    break;
                }
            }

            $mapped[$target] = $messages;
        }

        return $mapped;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function clean(string $type, array $data, string $formPath, string $storedPath): array
    {
        if ($type === 'rich_text' || $type === 'callout') {
            $data['content'] = $this->normalizer->normalize($data['content'] ?? null);
        }

        if ($type === 'section') {
            $columns = [];
            foreach ((array) ($data['columns'] ?? []) as $key => $column) {
                $i = count($columns);
                $columns[] = ['blocks' => $this->fromForm(
                    is_array($column) ? ($column['blocks'] ?? []) : [],
                    "{$formPath}.columns.{$key}.blocks",
                    "{$storedPath}.columns.{$i}.blocks",
                )];
            }
            $data['columns'] = $columns;
        }

        foreach (self::LISTS as $list) {
            if (isset($data[$list]) && is_array($data[$list])) {
                $data[$list] = array_values($data[$list]);
            }
        }

        foreach (['media_id', 'image_id', 'columns', 'category_id', 'count', 'depth', 'steps'] as $integer) {
            if (isset($data[$integer]) && is_numeric($data[$integer])) {
                $data[$integer] = (int) $data[$integer];
            }
        }

        foreach (['post_ids', 'plan_ids'] as $ids) {
            if (isset($data[$ids]) && is_array($data[$ids])) {
                $data[$ids] = array_values(array_map(fn ($id) => is_numeric($id) ? (int) $id : $id, $data[$ids]));
            }
        }

        foreach (['field_keys', 'filter_keys'] as $keys) {
            if (array_key_exists($keys, $data)) {
                $data[$keys] = array_values((array) $data[$keys]);
            }
        }

        foreach (['images', 'items', 'members', 'logos', 'projects'] as $list) {
            foreach ($data[$list] ?? [] as $i => $item) {
                if (is_array($item) && isset($item['media_id']) && is_numeric($item['media_id'])) {
                    $data[$list][$i]['media_id'] = (int) $item['media_id'];
                }

                if (is_array($item) && isset($item['links']) && is_array($item['links'])) {
                    $data[$list][$i]['links'] = array_values($item['links']);
                }
            }
        }

        return $data;
    }

    private function summary(BlockType $type, ?array $state): string
    {
        $text = $state['heading'] ?? $state['title'] ?? null;

        return is_string($text) && $text !== '' ? $type->name().': '.Str::limit($text, 50) : $type->name();
    }

    private function settings(BlockType $type): Section
    {
        $fields = [];

        foreach ($type->controls() as $control) {
            if (! in_array($control, BlockControls::IDENTITY, true)) {
                $fields[] = Select::make("settings.{$control}")->label(self::SETTING_LABELS[$control])
                    ->options($this->options($control))->placeholder('Default');
            }
        }

        $identity = [];

        if (in_array('anchor', $type->settingControls(), true)) {
            $identity[] = TextInput::make('settings.anchor')->label(self::SETTING_LABELS['anchor'])
                ->regex(BlockControls::ID_PATTERN)->maxLength(64)
                ->placeholder(fn (Get $get) => filled($get(self::ID_FIELD)) ? 'block-'.$get(self::ID_FIELD) : 'e.g. contact')
                ->helperText(fn (Get $get) => new HtmlString(filled($get(self::ID_FIELD))
                    ? 'Replaces the generated ID <code>block-'.e($get(self::ID_FIELD)).'</code>. Use it for #links and in custom CSS as <code>#your-id</code>.'
                    : 'An ID is generated when you save. Set your own for #links and custom CSS (<code>#your-id</code>).'));
        }

        if (in_array('css_class', $type->settingControls(), true)) {
            $identity[] = TextInput::make('settings.css_class')->label(self::SETTING_LABELS['css_class'])
                ->regex('/^\s*-?[A-Za-z_][A-Za-z0-9_-]*(\s+-?[A-Za-z_][A-Za-z0-9_-]*)*\s*$/')->maxLength(200)
                ->placeholder('e.g. promo dark-card')
                ->helperText(new HtmlString('Separate classes with spaces. Style them under Design › Custom CSS, e.g. <code>.promo { … }</code>. Every block of this type also has <code>[data-block-type="'.e($type->type()).'"]</code>.'));
        }

        return Section::make('Appearance')
            ->icon('heroicon-o-paint-brush')
            ->collapsed()
            ->compact()
            ->columns(3)
            ->schema([
                ...$fields,
                // Kept in sight while it is set, so nobody wonders why a block is missing.
                Select::make('settings.'.BlockControls::AUDIENCE)
                    ->label('Who sees it')
                    ->options(fn () => BlockAudience::options())
                    ->placeholder('Everyone')
                    ->visible(fn (Get $get) => Features::apps() || filled($get('settings.'.BlockControls::AUDIENCE)))
                    ->helperText('Others never receive it.'),
                ...($identity === [] ? [] : [Grid::make(2)->columnSpanFull()->schema($identity)]),
            ]);
    }

    /**
     * @return array<string, string>
     */
    private function options(string $control): array
    {
        $options = [];

        foreach (BlockControls::OPTIONS[$control] as $value) {
            $options[$value] = self::OPTION_LABELS[$control][$value] ?? Str::headline($value);
        }

        return $options;
    }

    /**
     * @return array<int, mixed>
     */
    private function fields(BlockType $type): array
    {
        if (($fields = (new SiteBlockFields($this))->for($type)) !== null) {
            return $fields;
        }

        return match ($type->type()) {
            'hero' => [
                $this->variant($type, ['centered' => 'Centred text', 'split' => 'Text beside image', 'background_image' => 'Text over image']),
                TextInput::make('heading')->required()->maxLength(160),
                Textarea::make('subheading')->rows(2)->maxLength(400),
                MediaPicker::make('image_id'),
                $this->buttons(),
            ],
            'rich_text' => [
                RichEditor::make('content')
                    ->label('Text')
                    ->json()
                    ->toolbarButtons([
                        ['bold', 'italic', 'underline', 'strike', 'link', 'code'],
                        ['h2', 'h3'],
                        ['alignStart', 'alignCenter', 'alignEnd'],
                        ['blockquote', 'codeBlock', 'bulletList', 'orderedList', 'horizontalRule'],
                        ['table'],
                        ['undo', 'redo'],
                    ])
                    ->fileAttachments(false)
                    ->required(),
            ],
            'image' => [
                MediaPicker::make('media_id')->required(),
                Grid::make(2)->schema([
                    TextInput::make('alt')->label('Alternative text')->maxLength(300)->helperText('Leave empty to use the text saved with the image.'),
                    Select::make('alignment')->options(['left' => 'Left', 'center' => 'Centre', 'right' => 'Right', 'wide' => 'Wide', 'full' => 'Full width'])->default('center')->required(),
                ]),
                TextInput::make('caption')->maxLength(500),
            ],
            'section' => [
                $this->variant($type, ['single' => 'One column', 'two_equal' => 'Two equal columns', 'two_asymmetric' => 'Wide and narrow column', 'three' => 'Three columns']),
                Repeater::make('columns')
                    ->schema([app(self::class)->makeBuilder('blocks', nested: true)])
                    ->default([['blocks' => []]])
                    ->minItems(1)->maxItems(3)
                    ->helperText('One column per column in the layout.')
                    ->addActionLabel('Add column'),
            ],
            'gallery' => [
                TextInput::make('heading')->maxLength(160),
                Grid::make(2)->schema([
                    Select::make('columns')->options([2 => '2', 3 => '3', 4 => '4'])->default(3)->required(),
                    Toggle::make('lightbox')->label('Open images full screen')->default(true),
                ]),
                Repeater::make('images')
                    ->schema([
                        MediaPicker::make('media_id')->required(),
                        TextInput::make('alt')->label('Alternative text')->maxLength(300),
                        TextInput::make('caption')->maxLength(300),
                    ])
                    ->columns(3)->minItems(1)->maxItems(48)->reorderableWithButtons()->addActionLabel('Add image'),
            ],
            'image_text' => [
                Grid::make(2)->schema([
                    MediaPicker::make('media_id')->required(),
                    Select::make('image_position')->options(['left' => 'Image on the left', 'right' => 'Image on the right'])->default('left')->required(),
                ]),
                TextInput::make('alt')->label('Alternative text')->maxLength(300),
                TextInput::make('eyebrow')->label('Small label above the heading')->maxLength(60),
                TextInput::make('heading')->required()->maxLength(160),
                Textarea::make('text')->rows(4)->maxLength(3000),
                $this->buttons(),
            ],
            'feature_grid' => [
                TextInput::make('heading')->maxLength(160),
                Textarea::make('intro')->rows(2)->maxLength(500),
                Select::make('columns')->options([2 => '2', 3 => '3', 4 => '4'])->default(3)->required(),
                Repeater::make('items')
                    ->label('Cards')
                    ->schema([
                        Select::make('icon')->options(array_combine(Icons::NAMES, array_map(fn ($n) => Str::headline($n), Icons::NAMES)))->searchable(),
                        TextInput::make('title')->required()->maxLength(120),
                        Textarea::make('description')->rows(2)->maxLength(500)->columnSpanFull(),
                        TextInput::make('link_label')->maxLength(60),
                        TextInput::make('link_url')->label('Link')->maxLength(2048)->placeholder('/contact or https://...'),
                    ])
                    ->columns(2)->minItems(1)->maxItems(12)->reorderableWithButtons()->collapsible()
                    ->itemLabel(fn (array $state) => $state['title'] ?? null)->addActionLabel('Add card'),
            ],
            'call_to_action' => [
                $this->variant($type, ['centered' => 'Centred', 'split' => 'Text left, buttons right']),
                TextInput::make('heading')->required()->maxLength(160),
                Textarea::make('text')->rows(2)->maxLength(500),
                $this->buttons(min: 1),
            ],
            'faq' => [
                TextInput::make('heading')->maxLength(160),
                Repeater::make('items')
                    ->label('Questions')
                    ->schema([
                        TextInput::make('question')->required()->maxLength(300),
                        Textarea::make('answer')->required()->rows(3)->maxLength(3000),
                    ])
                    ->minItems(1)->maxItems(40)->reorderableWithButtons()->collapsible()
                    ->itemLabel(fn (array $state) => $state['question'] ?? null)->addActionLabel('Add question'),
            ],
            'testimonials' => [
                $this->variant($type, ['grid' => 'Cards', 'featured' => 'Large quotes']),
                TextInput::make('heading')->maxLength(160),
                Repeater::make('items')
                    ->label('Testimonials')
                    ->schema([
                        Textarea::make('quote')->required()->rows(3)->maxLength(1000)->columnSpanFull(),
                        TextInput::make('name')->required()->maxLength(120),
                        TextInput::make('position')->maxLength(120),
                        TextInput::make('company')->maxLength(120),
                        MediaPicker::make('media_id', 'Photo'),
                    ])
                    ->columns(2)->minItems(1)->maxItems(12)->reorderableWithButtons()->collapsible()
                    ->itemLabel(fn (array $state) => $state['name'] ?? null)->addActionLabel('Add testimonial'),
            ],
            'video' => [
                TextInput::make('url')->label('YouTube or Vimeo address')->required()->maxLength(500)->placeholder('https://www.youtube.com/watch?v=...'),
                TextInput::make('title')->required()->maxLength(160)->helperText('Shown on the play button and read by screen readers.'),
                Grid::make(2)->schema([
                    TextInput::make('caption')->maxLength(300),
                    Select::make('aspect_ratio')->options(['16:9' => 'Widescreen (16:9)', '4:3' => 'Standard (4:3)', '1:1' => 'Square', '9:16' => 'Vertical (9:16)'])->default('16:9')->required(),
                ]),
            ],
            'files' => [
                TextInput::make('heading')->maxLength(160),
                Repeater::make('files')
                    ->schema([
                        MediaPicker::file('media_id')->required(),
                        TextInput::make('label')->maxLength(160)->placeholder('Defaults to the file name'),
                        TextInput::make('description')->maxLength(300),
                    ])
                    ->columns(3)->minItems(1)->maxItems(24)->reorderableWithButtons()
                    ->helperText('Only public files appear on the website.')
                    ->addActionLabel('Add file'),
            ],
            'form' => [
                Select::make('form_id')
                    ->label('Form')
                    ->options(fn () => Form::query()->orderBy('name')->get()->mapWithKeys(fn (Form $form) => [
                        $form->getKey() => $form->name.($form->is_enabled ? '' : ' (turned off)'),
                    ])->all())
                    ->required()
                    ->searchable()
                    ->helperText(new HtmlString('Build forms under <a class="underline" href="'.e(FormResource::getUrl()).'">Grow › Forms</a>.')),
                TextInput::make('heading')->maxLength(160),
                Textarea::make('intro')->maxLength(500)->rows(2),
            ],
            'reusable_section' => [
                Select::make('section_id')
                    ->label('Section')
                    ->options(fn () => ReusableSection::query()->orderBy('name')->get()->mapWithKeys(fn (ReusableSection $section) => [
                        $section->getKey() => $section->name.($section->isLive() ? '' : ' (not published)'),
                    ])->all())
                    ->required()
                    ->searchable()
                    ->helperText(new HtmlString('Edit it under <a class="underline" href="'.e(ReusableSectionResource::getUrl()).'">Publish › Reusable sections</a>. To change it only here, use Detach in this block\'s menu.')),
            ],
            'spacer' => [
                Grid::make(2)->schema([
                    Select::make('size')->options(['xs' => 'Extra small', 'sm' => 'Small', 'md' => 'Medium', 'lg' => 'Large', 'xl' => 'Extra large'])->default('md')->required(),
                    Select::make('divider')->options(['none' => 'No line', 'line' => 'Solid line', 'dashed' => 'Dashed line', 'dotted' => 'Dotted line'])->default('none')->required(),
                ]),
            ],
            default => [],
        };
    }

    /**
     * @param  array<string, string>  $labels
     */
    public function variant(BlockType $type, array $labels): Select
    {
        return Select::make('variant')
            ->label('Layout')
            ->options(array_intersect_key($labels, array_flip($type->variants())))
            ->default($type->defaults()['variant'] ?? $type->variants()[0])
            ->selectablePlaceholder(false)
            ->required()
            ->live();
    }

    private function buttons(int $min = 0): Repeater
    {
        $styles = [];
        foreach (HeroBlock::BUTTON_STYLES as $style) {
            $styles[$style] = Str::headline($style);
        }

        return Repeater::make('buttons')
            ->schema([
                TextInput::make('label')->required()->maxLength(60),
                TextInput::make('url')->label('Link')->required()->maxLength(2048)->placeholder('/contact, #section, https://...'),
                Select::make('style')->options($styles)->default('primary')->required(),
            ])
            ->columns(3)
            ->default([])
            ->minItems($min)
            ->maxItems(2)
            ->addActionLabel('Add button');
    }
}
