<?php

namespace App\Filament\Content;

use App\Blocks\BlockControls;
use App\Enums\ContentVisibility;
use App\Enums\PageTemplate;
use App\Models\AppRole;
use App\Models\Category;
use App\Models\Page;
use App\Models\Post;
use App\Models\SubscriptionPlan;
use App\Models\Tag;
use App\Models\User;
use App\Models\VersionedModel;
use App\Services\Content\ContentLinks;
use App\Services\Content\ContentValidator;
use App\Services\Website\SiteInfo;
use App\Support\Features;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Infolists\Components\TextEntry;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Group;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Shared editor layout for pages and posts: content on the left,
 * publishing settings on the right, search and sharing below.
 */
final class ContentForm
{
    /**
     * @return array<int, mixed>
     */
    public static function schema(bool $isPost): array
    {
        return [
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
                                ->label('URL')
                                ->prefix(url($isPost ? '/blog' : '/').($isPost ? '/' : ''))
                                ->required()
                                ->maxLength(120)
                                ->regex(ContentValidator::slugPattern($isPost ? Post::class : Page::class))
                                ->helperText($isPost ? 'Lowercase letters, numbers and dashes.' : 'Lowercase letters, numbers and dashes. Use / to place the page in a section, such as docs/installation.'),
                            ...($isPost ? [Textarea::make('excerpt')->rows(2)->maxLength(500)->helperText('Shown in post lists and used as the search description when none is set.')] : []),
                        ]),
                        BlockForm::builder(),
                    ])->columnSpan(['lg' => 2]),

                    Group::make([
                        self::statusSection(),
                        self::visibility(! $isPost),
                        ...($isPost ? self::postSettings() : self::pageSettings()),
                        Section::make('Featured image')->schema([
                            MediaPicker::make('featured_image_id', 'Image')->hiddenLabel(),
                        ]),
                        self::cssHooks($isPost),
                    ])->columnSpan(['lg' => 1]),
                ]),

            self::sharing($isPost ? '/blog/' : '/', $isPost),
        ];
    }

    /**
     * Who can open it. Shared by every kind of versioned content.
     */
    public static function visibility(bool $isPage = false): Section
    {
        return Section::make('Visibility')->schema([
            Select::make('visibility')
                ->options(fn (Get $get) => [
                    ContentVisibility::Public->value => 'Public',
                    ContentVisibility::Unlisted->value => 'Unlisted (anyone with the link)',
                    ContentVisibility::Password->value => 'Password protected',
                    ContentVisibility::Private->value => 'Private (signed-in staff only)',
                    ContentVisibility::Members->value => 'Subscribers only',
                    ...($isPage && (Features::apps() || $get('visibility') === ContentVisibility::SignedIn->value) ? [ContentVisibility::SignedIn->value => 'App screen (people who are signed in)'] : []),
                ])
                ->default(ContentVisibility::Public->value)
                ->selectablePlaceholder(false)
                ->required()
                ->live(),
            ...($isPage ? [Select::make('app_roles')
                ->label('Who it is for')
                ->multiple()
                ->options(fn () => AppRole::query()->orderBy('name')->pluck('name', 'key')->all())
                ->placeholder('Anyone signed in')
                ->visible(fn (Get $get) => $get('visibility') === ContentVisibility::SignedIn->value)
                ->helperText('Others are asked to sign in, or told it is not for them. It appears in the account of everyone who can open it.')] : []),
            TextInput::make('password')
                ->password()
                ->revealable()
                ->minLength(8)
                ->maxLength(200)
                ->visible(fn (Get $get) => $get('visibility') === ContentVisibility::Password->value)
                ->helperText(fn (?VersionedModel $record) => $record ? 'Leave empty to keep the current password.' : null),
            Select::make('plan_ids')
                ->label('Plans that can open it')
                ->multiple()
                ->disabled(fn (?VersionedModel $record) => ! ContentEditor::canChangeLiveSettings($record))
                ->options(fn () => SubscriptionPlan::query()->ordered()->pluck('name', 'id')->all())
                ->visible(fn (Get $get) => config('billing.enabled') && in_array($get('visibility'), [ContentVisibility::Public->value, ContentVisibility::Unlisted->value, ContentVisibility::Members->value], true))
                ->placeholder(fn (Get $get) => $get('visibility') === ContentVisibility::Members->value ? 'Any plan' : 'Everyone')
                ->helperText(fn (Get $get) => $get('visibility') === ContentVisibility::Members->value
                    ? 'Empty: anyone with an active plan. Applies when you save.'
                    : 'Pick plans to lock it to their members. Applies when you save.'),
        ]);
    }

    public static function statusSection(): Section
    {
        return Section::make('Status')
            ->hiddenOn('create')
            ->schema([
                TextEntry::make('state_summary')
                    ->hiddenLabel()
                    ->state(fn (?VersionedModel $record) => $record ? self::status($record) : null)
                    ->html(),
            ]);
    }

    /**
     * @param  string  $prefix  The address before the slug, such as "/blog/".
     */
    public static function sharing(string $prefix, bool $hasExcerpt): Section
    {
        return Section::make('Search engines and sharing')
            ->icon('heroicon-o-magnifying-glass')
            ->collapsed()
            ->columnSpanFull()
            ->columns(2)
            ->schema([
                TextEntry::make('seo_preview')
                    ->label('Search result preview')
                    ->columnSpanFull()
                    ->state(fn (Get $get) => self::searchPreview($get, $prefix, $hasExcerpt))
                    ->html(),
                TextInput::make('seo.title')->label('Search title')->maxLength(120)->live(onBlur: true)
                    ->helperText('Defaults to the title. Aim for under 60 characters.'),
                Textarea::make('seo.description')->label('Search description')->rows(2)->maxLength(320)->live(onBlur: true)
                    ->helperText('Aim for 120 to 160 characters.'),
                TextInput::make('seo.og_title')->label('Social sharing title')->maxLength(120),
                Textarea::make('seo.og_description')->label('Social sharing description')->rows(2)->maxLength(320),
                MediaPicker::make('seo.og_image_id', 'Social sharing image')->helperText('Defaults to the featured image. 1200 × 630 works best.'),
                TextInput::make('seo.canonical_url')->label('Canonical URL')->url()->maxLength(2048)
                    ->helperText('Only if this content first appeared elsewhere.'),
                Toggle::make('seo.noindex')->label('Hide from search engines'),
            ]);
    }

    /**
     * The HTML id and CSS classes on the page's outer element, for the
     * site's custom CSS (Design › Custom CSS).
     */
    private static function cssHooks(bool $isPost): Section
    {
        $kind = $isPost ? 'post' : 'page';

        return Section::make('Custom CSS')
            ->icon('heroicon-o-code-bracket')
            ->collapsed()
            ->schema([
                TextInput::make('css_id')
                    ->label('HTML ID')
                    ->maxLength(64)
                    ->regex(BlockControls::ID_PATTERN)
                    ->placeholder(fn (?VersionedModel $record) => $record ? "{$kind}-{$record->getKey()}" : "e.g. {$kind}-about")
                    ->helperText(fn (?VersionedModel $record) => new HtmlString($record
                        ? "Replaces the generated ID <code>{$kind}-{$record->getKey()}</code>. Target it with <code>#your-id</code>."
                        : "Generated when you save (<code>{$kind}-</code> and a number), or set your own.")),
                TextInput::make('css_class')
                    ->label('CSS classes')
                    ->maxLength(200)
                    ->regex('/^\s*-?[A-Za-z_][A-Za-z0-9_-]*(\s+-?[A-Za-z_][A-Za-z0-9_-]*)*\s*$/')
                    ->placeholder('e.g. dark-hero campaign')
                    ->helperText(new HtmlString('Separate with spaces. Both go on the element that wraps the header, content and footer, so <code>#your-id .site-header</code> works too.')),
            ]);
    }

    /**
     * @return array<int, Section>
     */
    private static function pageSettings(): array
    {
        return [
            Section::make('Layout')->schema([
                Select::make('template')
                    ->options([
                        PageTemplate::Default->value => 'Standard (title, then blocks)',
                        PageTemplate::Landing->value => 'Landing page (blocks only)',
                        PageTemplate::FullWidth->value => 'Full width',
                        PageTemplate::Narrow->value => 'Narrow (reading width)',
                        PageTemplate::Sidebar->value => 'With sidebar',
                        PageTemplate::Blank->value => 'Blank (no header or footer)',
                        PageTemplate::Docs->value => 'Documentation (sidebar menu and contents)',
                    ])
                    ->default(PageTemplate::Default->value)
                    ->selectablePlaceholder(false)
                    ->required(),
                Toggle::make('show_header')->label('Show site header')->default(true),
                Toggle::make('show_footer')->label('Show site footer')->default(true),
            ]),
        ];
    }

    /**
     * @return array<int, Section>
     */
    private static function postSettings(): array
    {
        return [
            Section::make('Post settings')->schema([
                Select::make('author_id')
                    ->label('Author')
                    ->options(fn () => User::query()->whereHas('roles')->orderBy('name')->pluck('name', 'id'))
                    ->default(fn () => Auth::id())
                    ->searchable()
                    ->required()
                    ->disabled(fn () => Gate::denies('assignAuthor', Post::class))
                    ->dehydrated(),
                Select::make('category_ids')
                    ->label('Categories')
                    ->multiple()
                    ->options(fn () => Category::query()->orderBy('name')->pluck('name', 'id'))
                    ->searchable(),
                Select::make('tag_ids')
                    ->label('Tags')
                    ->multiple()
                    ->options(fn () => Tag::query()->orderBy('name')->pluck('name', 'id'))
                    ->searchable(),
                Toggle::make('featured')->label('Feature on the blog'),
                Toggle::make('toc_enabled')->label('Show a table of contents'),
                Toggle::make('comments_enabled')
                    ->label('Allow comments')
                    ->disabled(fn (?VersionedModel $record) => ! ContentEditor::canChangeLiveSettings($record))
                    ->default(true)
                    ->helperText(fn () => Features::enabled(Features::COMMENTS)
                        ? 'Changes straight away, without publishing.'
                        : 'Comments are off for the whole website (Posts › Comments › Settings).'),
            ]),
        ];
    }

    private static function status(VersionedModel $record): HtmlString
    {
        $state = $record->state();
        $lines = ['<strong>'.e(Str::headline($state->value)).'</strong>'];

        if ($record->isLive()) {
            $url = ContentLinks::live($record);
            $lines[] = $url === null
                ? 'Shown in lists. This collection has no pages of its own.'
                : 'Live at <a href="'.e($url).'" target="_blank" rel="noopener" class="underline">'.e($url).'</a>';

            if ($record->hasUnpublishedChanges()) {
                $lines[] = 'The saved draft has changes that are not live yet.';
            }
        }

        if ($record->scheduled_at) {
            $lines[] = 'Scheduled for '.e($record->scheduled_at->timezone(config('app.timezone'))->toDayDateTimeString());
        }

        return new HtmlString(implode('<br>', $lines));
    }

    private static function searchPreview(Get $get, string $prefix, bool $hasExcerpt): HtmlString
    {
        $site = app(SiteInfo::class)->name();
        $title = $get('seo.title') ?: ($get('title') ? $get('title').' – '.$site : $site);
        $description = $get('seo.description') ?: ($hasExcerpt ? $get('excerpt') : null) ?: app(SiteInfo::class)->description();
        $url = url($prefix.($get('slug') ?: ''));

        return new HtmlString(
            '<div style="max-width:600px;font-family:arial,sans-serif">'
            .'<div style="color:#4d5156;font-size:12px">'.e($url).'</div>'
            .'<div style="color:#1a0dab;font-size:18px;line-height:1.3">'.e(Str::limit((string) $title, 60)).'</div>'
            .'<div style="color:#4d5156;font-size:13px">'.e(Str::limit((string) $description, 160)).'</div>'
            .'</div>'
        );
    }
}
