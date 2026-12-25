<?php

namespace App\Filament\Pages;

use App\Filament\AdminGroups;
use App\Models\Category;
use App\Models\DesignPreviewToken;
use App\Models\DesignVersion;
use App\Models\Page as ContentPage;
use App\Models\Post;
use App\Models\SiteDesign;
use App\Models\User;
use App\Services\Content\Exceptions\ContentConflictException;
use App\Services\Design\Contrast;
use App\Services\Design\CustomCss;
use App\Services\Design\DesignDocument;
use App\Services\Design\DesignPreview;
use App\Services\Design\SiteDesignService;
use App\Services\Design\ThemeCss;
use App\Services\Design\ThemeOptions;
use App\Services\Design\ThemePresetLibrary;
use Filament\Actions\Action;
use Filament\Actions\ActionGroup;
use Filament\Forms\Components\CodeEditor;
use Filament\Forms\Components\CodeEditor\Enums\Language;
use Filament\Forms\Components\ColorPicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Callout;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Exceptions\Halt;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * The website design: theme, header, footer and menus, edited as one draft
 * with a live preview of the real public pages beside it. Nothing changes
 * on the live site until "Publish".
 *
 * @property-read Schema $form
 */
class Design extends Page implements HasForms
{
    use InteractsWithForms;

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-paint-brush';

    /** In Publish, after Pages. */
    protected static string|\UnitEnum|null $navigationGroup = AdminGroups::PUBLISH;

    protected static ?int $navigationSort = 2;

    protected static ?string $slug = 'design';

    protected static ?string $title = 'Design';

    protected string $view = 'filament.pages.design';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public int $lockVersion = 0;

    /** Fingerprint of the form as last loaded or saved, to spot unsaved edits. */
    public string $savedFingerprint = '';

    /** Fingerprint of the form as the preview last showed it. */
    public string $previewFingerprint = '';

    /** @var array<string, string> A hash of each part of the design the preview shows, to tell a style change from a reload. */
    public array $previewParts = [];

    /** True while an edit is incomplete, so the preview still shows the last valid version. */
    public bool $previewPaused = false;

    public static function canAccess(): bool
    {
        return (bool) Auth::user()?->can(DesignPreview::ABILITY);
    }

    public function mount(): void
    {
        $this->loadDraft();
    }

    public function getSubheading(): ?string
    {
        $state = $this->design()->state();

        if ($state->publishedVersion === null) {
            return 'Not published yet: the website uses the default design.';
        }

        return $state->hasUnpublishedChanges()
            ? 'You have unpublished changes. Visitors still see version '.$state->publishedVersion->version_number.'.'
            : 'Live: version '.$state->publishedVersion->version_number.', published '.$state->published_at?->diffForHumans().'.';
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->statePath('data')
            ->components([
                Tabs::make('design')
                    ->persistTabInQueryString()
                    ->tabs([
                        Tab::make('Theme')->icon('heroicon-o-swatch')->schema($this->themeTab()),
                        Tab::make('Header')->icon('heroicon-o-bars-3')->schema($this->headerTab()),
                        Tab::make('Footer')->icon('heroicon-o-bars-3-bottom-left')->schema($this->footerTab()),
                        Tab::make('Menus')->icon('heroicon-o-queue-list')->schema($this->menusTab()),
                        Tab::make('Custom CSS')->icon('heroicon-o-code-bracket')->schema($this->customCssTab()),
                    ]),
            ]);
    }

    /**
     * @return array<int, Action|ActionGroup>
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('save')
                ->label('Save draft')
                ->icon('heroicon-o-check')
                ->color('gray')
                ->keyBindings(['mod+s'])
                ->action(fn () => $this->saveDraft()),
            Action::make('publish')
                ->label('Publish')
                ->icon('heroicon-o-rocket-launch')
                ->requiresConfirmation()
                ->modalHeading('Publish the website design?')
                ->modalDescription('Your changes are saved first. Then the theme, header, footer and menus go live together.')
                ->modalSubmitActionLabel('Publish')
                ->action(fn () => $this->publish()),
            ActionGroup::make([
                Action::make('openPreview')
                    ->label('Open preview in a new tab')
                    ->icon('heroicon-o-arrow-top-right-on-square')
                    ->url(fn () => route('design.preview.start'), shouldOpenInNewTab: true),
                Action::make('shareLink')
                    ->label('Create a preview link')
                    ->icon('heroicon-o-link')
                    ->modalHeading('Create a preview link')
                    ->modalDescription('Anyone with the link can see this version of the design on the website until it expires. Your changes are saved first.')
                    ->schema([
                        Select::make('hours')
                            ->label('Link works for')
                            ->options([24 => '1 day', 72 => '3 days', 168 => '7 days', 336 => '14 days'])
                            ->default(72)
                            ->selectablePlaceholder(false)
                            ->required(),
                    ])
                    ->modalSubmitActionLabel('Create link')
                    ->action(fn (array $data) => $this->createPreviewLink((int) $data['hours'])),
                Action::make('discard')
                    ->label('Discard unpublished changes')
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->color('danger')
                    ->visible(fn () => $this->design()->state()->publishedVersion !== null && $this->design()->state()->hasUnpublishedChanges())
                    ->requiresConfirmation()
                    ->modalDescription('The draft goes back to the live design. Earlier versions stay in the history.')
                    ->action(fn () => $this->discard()),
            ])->label('More')->icon('heroicon-m-ellipsis-vertical')->button()->color('gray'),
        ];
    }

    public function saveDraft(bool $notify = true): bool
    {
        $input = $this->form->getState();

        try {
            $before = $this->design()->state()->draft_version_id;
            $state = $this->design()->saveDraft($this->actor(), $input, $this->lockVersion);
        } catch (ValidationException $e) {
            $this->failValidation($e);
        } catch (ContentConflictException $e) {
            $this->conflict($e);
        }

        $this->lockVersion = $state->lock_version;
        $this->savedFingerprint = $this->fingerprint();
        app(DesignPreview::class)->forgetWorkingCopy($this->actor());
        $this->dispatch('design-saved');

        if ($notify) {
            Notification::make()
                ->title($state->draft_version_id === $before ? 'No changes to save' : 'Draft saved. Publish to update the live website.')
                ->success()
                ->send();
        }

        return true;
    }

    public function publish(): void
    {
        $this->saveIfChanged();

        try {
            $before = $this->design()->state()->published_version_id;
            $state = $this->design()->publish($this->actor(), $this->lockVersion);
        } catch (ContentConflictException $e) {
            $this->conflict($e);
        }

        $this->lockVersion = $state->lock_version;
        $this->dispatch('design-saved');

        Notification::make()
            ->title($state->published_version_id === $before ? 'Nothing new to publish' : 'Published. The website now uses this design.')
            ->success()
            ->send();
    }

    public function discard(): void
    {
        try {
            $this->design()->discardDraft($this->actor(), $this->lockVersion);
        } catch (ContentConflictException $e) {
            $this->conflict($e);
        }

        $this->loadDraft();
        $this->dispatch('design-saved');

        Notification::make()->title('Unpublished changes discarded')->success()->send();
    }

    public function restoreVersion(int $versionId): void
    {
        $version = DesignVersion::query()->findOrFail($versionId);

        try {
            $this->design()->restore($this->actor(), $version, $this->lockVersion);
        } catch (ContentConflictException $e) {
            $this->conflict($e);
        }

        $this->loadDraft();
        $this->dispatch('design-saved');

        Notification::make()
            ->title('Version '.$version->version_number.' restored as the draft')
            ->body('Publish to put it live.')
            ->success()
            ->send();
    }

    public function createPreviewLink(int $hours): void
    {
        $this->saveIfChanged();

        $state = $this->design()->state();
        $version = $state->draftVersion ?? $state->publishedVersion;

        if ($version === null) {
            $this->design()->saveDraft($this->actor(), $this->form->getState(), $this->lockVersion, 'created');
            $state = $this->design()->state();
            $this->lockVersion = $state->lock_version;
            $version = $state->draftVersion;
        }

        ['token' => $token, 'link' => $link] = app(DesignPreview::class)->createLink($this->actor(), $version, $hours);
        $url = route('design.preview.link', ['token' => $token]);

        $this->js('navigator.clipboard?.writeText('.json_encode($url).')');

        Notification::make()
            ->title('Preview link copied')
            ->body(new HtmlString('Share it with anyone who should see version '.$version->version_number.'. It works until '.e($link->expires_at->toDayDateTimeString()).'.<br><span class="break-all select-all font-mono text-xs">'.e($url).'</span>'))
            ->success()
            ->persistent()
            ->send();
    }

    public function revokePreviewLink(int $id): void
    {
        app(DesignPreview::class)->revoke($this->actor(), DesignPreviewToken::query()->findOrFail($id));

        Notification::make()->title('Preview link revoked')->success()->send();
    }

    /**
     * Latest versions, newest first, for the history list.
     *
     * @return Collection<int, DesignVersion>
     */
    public function versions(): Collection
    {
        return DesignVersion::query()->with('creator')->orderByDesc('version_number')->limit((int) config('cms.revisions.design_keep', 10))->get();
    }

    /**
     * @return Collection<int, DesignPreviewToken>
     */
    public function previewLinks(): Collection
    {
        return DesignPreviewToken::query()->active()->with(['designVersion', 'creator'])->latest()->get();
    }

    /**
     * After every change in the form, show it in the preview without saving:
     * new styles are swapped in place, other changes reload the frame.
     */
    public function rendering(): void
    {
        $fingerprint = $this->fingerprint();

        if ($fingerprint === $this->previewFingerprint) {
            return;
        }

        $previews = app(DesignPreview::class);

        if ($fingerprint === $this->savedFingerprint) {
            $previews->forgetWorkingCopy($this->actor());
            $design = $this->design()->draft();
        } else {
            try {
                $design = $this->design()->validated($this->actor(), (array) $this->form->getRawState());
            } catch (ValidationException) {
                $this->previewPaused = true;

                return;
            }

            $previews->putWorkingCopy($this->actor(), $design);
        }

        $this->previewFingerprint = $fingerprint;
        $this->previewPaused = false;

        $parts = $this->previewPartsOf($design);
        $changed = array_keys(array_diff_assoc($parts, $this->previewParts));
        $this->previewParts = $parts;

        if ($changed === []) {
            return;
        }

        $this->dispatch('design-preview-changed',
            themeCss: app(ThemeCss::class)->render($design['theme']),
            customCss: (string) ($design['custom_css']['website'] ?? ''),
            reload: array_diff($changed, ['theme', 'custom_css']) !== [],
        );
    }

    public function hasUnsavedChanges(): bool
    {
        return $this->fingerprint() !== $this->savedFingerprint;
    }

    public function stateOf(): SiteDesign
    {
        return $this->design()->state();
    }

    /**
     * @return list<string>
     */
    public function contrastWarnings(): array
    {
        return Contrast::warnings((array) data_get($this->data, 'theme.colors', []));
    }

    // ---------------------------------------------------------------------
    // Tabs
    // ---------------------------------------------------------------------

    /**
     * @return array<int, mixed>
     */
    private function themeTab(): array
    {
        $colorSection = fn (string $mode, string $heading, string $icon): Section => Section::make($heading)
            ->icon($icon)
            ->collapsible()
            ->collapsed($mode === 'dark')
            ->columns(['default' => 2, 'md' => 3, 'xl' => 4])
            ->schema(array_map(
                fn (string $key, string $label) => ColorPicker::make("theme.colors.{$mode}.{$key}")
                    ->label($label)
                    ->required()
                    ->regex('/^#[0-9a-fA-F]{6}$/')
                    ->live(debounce: 600),
                array_keys(ThemeOptions::COLORS),
                ThemeOptions::COLORS,
            ));

        return [
            Section::make('Theme preset')
                ->icon('heroicon-o-swatch')
                ->description(fn () => $this->presetDescription())
                ->compact()
                ->key('themePreset')
                ->schema([Hidden::make('theme.preset')])
                ->headerActions([
                    Action::make('choosePreset')
                        ->label('Choose a preset')
                        ->icon('heroicon-o-squares-2x2')
                        ->size('sm')
                        ->action(function (): void {
                            // Keep what is unsaved here: presets work on the saved draft.
                            $this->saveIfChanged();
                            $this->redirect(ThemePresets::getUrl());
                        }),
                ]),
            $colorSection('light', 'Colours: light mode', 'heroicon-o-sun'),
            $colorSection('dark', 'Colours: dark mode', 'heroicon-o-moon'),
            Callout::make(fn () => $this->contrastWarnings() === [] ? 'Colour contrast looks good' : 'Some colours are hard to read')
                ->description(fn () => $this->contrastDescription())
                ->status(fn () => $this->contrastWarnings() === [] ? 'success' : 'warning'),
            Section::make('Typography')
                ->icon('heroicon-o-language')
                ->collapsible()
                ->collapsed()
                ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                ->schema($this->optionSelects('typography')),
            Section::make('Layout and components')
                ->icon('heroicon-o-squares-2x2')
                ->collapsible()
                ->collapsed()
                ->columns(['default' => 1, 'md' => 2, 'xl' => 3])
                ->schema($this->optionSelects('layout')),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function headerTab(): array
    {
        return [
            Section::make('Layout')
                ->icon('heroicon-o-view-columns')
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    Select::make('header.layout')->label('Header layout')->options(DesignDocument::HEADER_LAYOUTS)->selectablePlaceholder(false)->required(),
                    Select::make('header.menu')->label('Navigation menu')->options(fn () => $this->menuOptions())->placeholder('No menu'),
                    Select::make('header.mobile_navigation')->label('Menu on phones')->options(DesignDocument::MOBILE_NAVIGATION)->selectablePlaceholder(false)->required(),
                    Text::make(new HtmlString('The logo comes from <a class="underline" href="'.e(SiteSettings::getUrl()).'">Site Settings &rsaquo; Site &rsaquo; Logo</a>.'))->columnSpanFull(),
                ]),
            Section::make('Options')
                ->icon('heroicon-o-adjustments-horizontal')
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    Toggle::make('header.sticky')->label('Sticky header'),
                    Toggle::make('header.show_theme_toggle')->label('Light / dark mode switch'),
                    Toggle::make('header.show_search')->label('Search button'),
                    Toggle::make('header.show_login')->label('Log in link')->helperText('Needs member accounts.'),
                    Toggle::make('header.show_register')->label('Sign up link')->helperText('Needs registration on.'),
                ]),
            Section::make('Buttons')
                ->icon('heroicon-o-cursor-arrow-rays')
                ->description('Leave both fields empty to hide a button.')
                ->collapsible()
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    TextInput::make('header.primary_cta.label')->label('Main button label')->maxLength(40),
                    TextInput::make('header.primary_cta.url')->label('Main button link')->placeholder('/contact')->maxLength(2048),
                    TextInput::make('header.secondary_cta.label')->label('Second button label')->maxLength(40),
                    TextInput::make('header.secondary_cta.url')->label('Second button link')->maxLength(2048),
                ]),
            Section::make('Announcement bar')
                ->icon('heroicon-o-megaphone')
                ->description('A one-line message above the header.')
                ->collapsible()
                ->collapsed()
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    Toggle::make('header.announcement.enabled')->label('Show the announcement')->live()->columnSpanFull(),
                    TextInput::make('header.announcement.text')->label('Message')->maxLength(160)->required(fn (Get $get) => (bool) $get('header.announcement.enabled'))->columnSpanFull(),
                    TextInput::make('header.announcement.link_label')->label('Link label')->maxLength(40),
                    TextInput::make('header.announcement.url')->label('Link')->maxLength(2048)->columnSpan(['md' => 2]),
                ]),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function footerTab(): array
    {
        return [
            Section::make('Columns')
                ->icon('heroicon-o-view-columns')
                ->description('Up to four columns of links, each showing one menu.')
                ->schema([
                    Repeater::make('footer.columns')
                        ->hiddenLabel()
                        ->schema([
                            TextInput::make('heading')->label('Heading')->maxLength(60),
                            Select::make('menu')->label('Menu')->options(fn () => $this->menuOptions())->placeholder('No menu'),
                        ])
                        ->columns(2)
                        ->maxItems(4)
                        ->defaultItems(0)
                        ->addActionLabel('Add column')
                        ->reorderable()
                        ->itemLabel(fn (array $state) => $state['heading'] ?? null),
                ]),
            Section::make('About')
                ->icon('heroicon-o-building-office')
                ->collapsible()
                ->columns(['default' => 1, 'md' => 2])
                ->schema([
                    Toggle::make('footer.show_logo')->label('Show the logo'),
                    Toggle::make('footer.show_powered_by')->label('Show "Powered by Press by C"'),
                    Toggle::make('footer.show_source_link')->label('Show a "Source code" link')->helperText('Keep this on if you changed the code of Press by C: its license asks you to offer visitors your version. Set the address in Site Settings › Site › Miscellaneous.')->columnSpanFull(),
                    Textarea::make('footer.description')->label('Description')->helperText('Leave empty to use the site description.')->rows(2)->maxLength(500)->columnSpanFull(),
                    TextInput::make('footer.copyright')->label('Copyright')->helperText('{year} and {site} are filled in for you.')->maxLength(200),
                    Select::make('footer.legal_menu')->label('Legal links menu')->options(fn () => $this->menuOptions())->placeholder('No menu'),
                ]),
            Section::make('Contact')
                ->icon('heroicon-o-envelope')
                ->collapsible()
                ->collapsed()
                ->columns(['default' => 1, 'md' => 3])
                ->schema([
                    TextInput::make('footer.contact.email')->label('Email')->email()->maxLength(254),
                    TextInput::make('footer.contact.phone')->label('Phone')->tel()->maxLength(40),
                    TextInput::make('footer.contact.address')->label('Address')->maxLength(300),
                ]),
            Section::make('Social links')
                ->icon('heroicon-o-share')
                ->collapsible()
                ->collapsed()
                ->schema([
                    Repeater::make('footer.social')
                        ->hiddenLabel()
                        ->schema([
                            Select::make('network')->label('Network')->options(DesignDocument::SOCIAL_NETWORKS)->required(),
                            TextInput::make('url')->label('Profile address')->url()->required()->maxLength(2048),
                        ])
                        ->columns(2)
                        ->maxItems(12)
                        ->defaultItems(0)
                        ->addActionLabel('Add social link')
                        ->reorderable()
                        ->itemLabel(fn (array $state) => DesignDocument::SOCIAL_NETWORKS[$state['network'] ?? ''] ?? null),
                ]),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function customCssTab(): array
    {
        $editor = fn (string $area): CodeEditor => CodeEditor::make("custom_css.{$area}")
            ->hiddenLabel()
            ->language(Language::Css)
            ->rule(fn (): \Closure => function (string $attribute, mixed $value, \Closure $fail): void {
                if (is_string($value) && ($error = CustomCss::error($value)) !== null) {
                    $fail($error);
                }
            });

        return [
            Section::make('Website')
                ->icon('heroicon-o-globe-alt')
                ->description('Loads last on every visitor page. Preview, then publish.')
                ->collapsible()
                ->schema([
                    Text::make(new HtmlString(
                        'Hooks to target: every block has an ID such as <code>#block-01j…</code> (rename it under the block\'s Appearance › HTML ID), '
                        .'<code>[data-block-type="hero"]</code> and any CSS classes you give it. Each page and post wraps everything in '
                        .'<code>#page-12</code> or <code>#post-7</code> (rename it in its Custom CSS panel), with <code>[data-view="blog"]</code> for listings, '
                        .'search and other views, and <code>.site-header</code> / <code>.site-footer</code> inside.'
                    )),
                    $editor('website')->helperText('Kept with the design, so updates never replace it. Not allowed: "<", @import, javascript: and expression(). Files it loads with url() show only on pages without a form, search or comments, as they could send out what visitors type.'),
                ]),
            Section::make('Admin panel')
                ->icon('heroicon-o-squares-2x2')
                ->description(fn () => $this->actor()->isSuperAdmin() ? 'Loads last in the admin once published.' : 'Only super admins can change this.')
                ->collapsible()
                ->collapsed()
                ->schema([
                    $editor('admin')
                        ->disabled(fn () => ! $this->actor()->isSuperAdmin())
                        ->helperText('If it ever hides the admin, add ?safe-css to any admin address to load the admin without it.'),
                ]),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function menusTab(): array
    {
        return [
            Text::make('Menus are lists of links. Pick one for the header, footer columns and legal links. Links to pages that are not published are left out on the website.'),
            Select::make('docs.menu')
                ->label('Documentation sidebar')
                ->options(fn () => $this->menuOptions())
                ->placeholder('No menu')
                ->helperText('Shown beside pages that use the Documentation layout. Top-level links become sections, their sub-links the pages in each.'),
            Repeater::make('menus')
                ->hiddenLabel()
                ->schema([
                    Hidden::make('id')->default(fn () => (string) Str::uuid()),
                    TextInput::make('name')->label('Menu name')->required()->maxLength(60)->live(onBlur: true),
                    Repeater::make('items')
                        ->label('Links')
                        ->schema([
                            ...$this->menuItemFields(),
                            Repeater::make('children')
                                ->label('Drop-down links')
                                ->schema($this->menuItemFields())
                                ->columns(['default' => 1, 'md' => 3])
                                ->maxItems(20)
                                ->defaultItems(0)
                                ->collapsible()
                                ->collapsed()
                                ->addActionLabel('Add drop-down link')
                                ->itemLabel(fn (array $state) => $this->menuItemLabel($state))
                                ->columnSpanFull(),
                        ])
                        ->columns(['default' => 1, 'md' => 3])
                        ->maxItems(DesignDocument::MAX_MENU_ITEMS)
                        ->defaultItems(0)
                        ->collapsible()
                        ->collapsed()
                        ->reorderable()
                        ->addActionLabel('Add link')
                        ->itemLabel(fn (array $state) => $this->menuItemLabel($state)),
                ])
                ->maxItems(DesignDocument::MAX_MENUS)
                ->defaultItems(0)
                ->collapsible()
                ->addActionLabel('Add menu')
                ->itemLabel(fn (array $state) => $state['name'] ?? 'New menu'),
        ];
    }

    /**
     * @return array<int, mixed>
     */
    private function menuItemFields(): array
    {
        return [
            Hidden::make('id')->default(fn () => (string) Str::uuid()),
            Select::make('type')
                ->label('Links to')
                ->options(DesignDocument::MENU_ITEM_TYPES)
                ->required()
                ->live(),
            Select::make('target')
                ->label(fn (Get $get) => match ($get('type')) {
                    'post' => 'Post',
                    'category' => 'Category',
                    'anchor' => 'On page (optional)',
                    default => 'Page',
                })
                ->options(fn (Get $get) => $this->targetOptions((string) $get('type')))
                ->searchable()
                ->visible(fn (Get $get) => in_array($get('type'), ['page', 'post', 'category', 'anchor'], true))
                ->required(fn (Get $get) => in_array($get('type'), ['page', 'post', 'category'], true)),
            TextInput::make('url')
                ->label('Address')
                ->placeholder('https://example.com or /contact')
                ->maxLength(2048)
                ->visible(fn (Get $get) => $get('type') === 'url')
                ->required(fn (Get $get) => $get('type') === 'url'),
            TextInput::make('anchor')
                ->label('Section ID')
                ->prefix('#')
                ->helperText('The anchor set on the block.')
                ->maxLength(64)
                ->visible(fn (Get $get) => $get('type') === 'anchor')
                ->required(fn (Get $get) => $get('type') === 'anchor'),
            TextInput::make('label')
                ->label('Label')
                ->placeholder(fn (Get $get) => in_array($get('type'), ['page', 'post', 'category'], true) ? 'Uses the title' : null)
                ->maxLength(60)
                ->required(fn (Get $get) => in_array($get('type'), ['url', 'anchor', 'blog'], true))
                ->live(onBlur: true),
            Toggle::make('new_tab')->label('Open in a new tab')->inline(false),
        ];
    }

    // ---------------------------------------------------------------------
    // Presets
    // ---------------------------------------------------------------------

    private function presetDescription(): string
    {
        $theme = (array) data_get($this->data, 'theme', []);
        $label = $this->presets()->label((string) ($theme['preset'] ?? ''));

        if ($label === null) {
            return 'A custom theme. Choose a preset to start again from one.';
        }

        return ($this->presets()->matches($theme) ? "Based on {$label}." : "Based on {$label}, with your changes.")
            .' Choosing a preset saves your changes here first.';
    }

    private function contrastDescription(): HtmlString
    {
        $warnings = $this->contrastWarnings();

        if ($warnings === []) {
            return new HtmlString('Text and buttons pass the 4.5:1 AA check. Still review the preview.');
        }

        return new HtmlString('<ul class="list-disc space-y-0.5 ps-4">'.collect($warnings)->map(fn (string $w) => '<li>'.e($w).'</li>')->implode('').'</ul>');
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * @return array<int, Select>
     */
    private function optionSelects(string $group): array
    {
        $fields = [];

        foreach (self::optionLabels() as $path => $options) {
            if (! str_starts_with($path, $group.'.')) {
                continue;
            }

            $fields[] = Select::make("theme.{$path}")
                ->label(Str::headline(Str::after($path, '.')))
                ->options($options)
                ->selectablePlaceholder(false)
                ->required();
        }

        return $fields;
    }

    /**
     * Readable labels for every typography and layout option, keyed like
     * ThemeOptions::choices(). Numeric keys (font weights) become integers.
     *
     * @return array<string, array<int|string, string>>
     */
    public static function optionLabels(): array
    {
        $fonts = array_map(fn (array $font) => $font['label'], ThemeOptions::FONTS);

        return [
            'typography.heading_font' => $fonts,
            'typography.body_font' => $fonts,
            'typography.base_size' => ['sm' => 'Small (15px)', 'md' => 'Medium (16px)', 'lg' => 'Large (17px)'],
            'typography.scale' => ['compact' => 'Compact', 'default' => 'Balanced', 'dramatic' => 'Dramatic'],
            'typography.heading_weight' => ThemeOptions::HEADING_WEIGHT,
            'typography.body_weight' => ThemeOptions::BODY_WEIGHT,
            'typography.line_height' => ['tight' => 'Tight', 'normal' => 'Normal', 'relaxed' => 'Relaxed'],
            'layout.container' => ['narrow' => 'Narrow (1024px)', 'default' => 'Default (1152px)', 'wide' => 'Wide (1280px)'],
            'layout.content' => ['narrow' => 'Narrow (640px)', 'default' => 'Default (736px)', 'wide' => 'Wide (864px)'],
            'layout.density' => ['compact' => 'Compact', 'comfortable' => 'Comfortable', 'spacious' => 'Spacious'],
            'layout.section_spacing' => ['sm' => 'Small', 'md' => 'Medium', 'lg' => 'Large'],
            'layout.radius' => ['none' => 'Square corners', 'sm' => 'Small', 'md' => 'Medium', 'lg' => 'Large'],
            'layout.border' => ['none' => 'No borders', 'subtle' => 'Subtle (1px)', 'strong' => 'Strong (2px)'],
            'layout.shadow' => ['none' => 'No shadows', 'soft' => 'Soft', 'strong' => 'Strong'],
            'layout.button' => ThemeOptions::BUTTON,
            'layout.card' => ThemeOptions::CARD,
        ];
    }

    /**
     * @return array<string, string>
     */
    private function menuOptions(): array
    {
        return collect((array) data_get($this->data, 'menus', []))
            ->filter(fn ($menu) => is_array($menu) && filled($menu['id'] ?? null))
            ->mapWithKeys(fn (array $menu) => [$menu['id'] => filled($menu['name'] ?? null) ? $menu['name'] : 'Untitled menu'])
            ->all();
    }

    /**
     * @return array<int, string>
     */
    private function targetOptions(string $type): array
    {
        $versioned = fn ($query) => $query->orderBy('draft_title')->limit(500)->get()
            ->mapWithKeys(fn ($item) => [$item->getKey() => ($item->draft_title ?: 'Untitled').($item->isLive() ? '' : ' (not published)')])
            ->all();

        return match ($type) {
            'page', 'anchor' => $versioned(ContentPage::query()),
            'post' => $versioned(Post::query()),
            'category' => Category::query()->orderBy('name')->pluck('name', 'id')->all(),
            default => [],
        };
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function menuItemLabel(array $state): string
    {
        $type = DesignDocument::MENU_ITEM_TYPES[$state['type'] ?? ''] ?? 'Link';

        return filled($state['label'] ?? null) ? $state['label'].' · '.$type : $type;
    }

    private function saveIfChanged(): void
    {
        if ($this->hasUnsavedChanges() || $this->design()->state()->draftVersion === null) {
            $this->saveDraft(notify: false);
        }
    }

    private function loadDraft(): void
    {
        $state = $this->design()->state();
        $this->lockVersion = $state->lock_version;
        $this->form->fill($this->design()->draft());
        $this->savedFingerprint = $this->fingerprint();

        // The preview reloads with the saved draft.
        app(DesignPreview::class)->forgetWorkingCopy($this->actor());
        $this->previewFingerprint = $this->savedFingerprint;
        $this->previewParts = $this->previewPartsOf($this->design()->draft());
        $this->previewPaused = false;
    }

    /**
     * @param  array<string, mixed>  $design
     * @return array<string, string>
     */
    private function previewPartsOf(array $design): array
    {
        return array_map(fn (mixed $part): string => md5((string) json_encode($part)), $design);
    }

    private function fingerprint(): string
    {
        return md5((string) json_encode(DesignDocument::hydrate((array) $this->form->getRawState())));
    }

    /**
     * Show the service's validation errors on the matching fields.
     */
    private function failValidation(ValidationException $e): never
    {
        Notification::make()
            ->title('The design could not be saved')
            ->body(collect($e->errors())->flatten()->take(3)->implode(' '))
            ->danger()
            ->send();

        throw ValidationException::withMessages(
            collect($e->errors())->mapWithKeys(fn (array $messages, string $key) => [$this->formKey($key) => $messages])->all(),
        );
    }

    private function conflict(ContentConflictException $e): never
    {
        Notification::make()->title($e->getMessage())->danger()->persistent()->send();

        throw new Halt;
    }

    /**
     * "menus.0.items.1.label" (list positions) to the form's state path,
     * where repeater items have generated keys.
     */
    private function formKey(string $key): string
    {
        $state = $this->data;
        $path = [];

        foreach (explode('.', $key) as $segment) {
            if (is_array($state) && ctype_digit($segment) && ! array_is_list($state)) {
                $segment = (string) (array_keys($state)[(int) $segment] ?? $segment);
            }

            $path[] = $segment;
            $state = is_array($state) ? ($state[$segment] ?? null) : null;
        }

        return 'data.'.implode('.', $path);
    }

    private function design(): SiteDesignService
    {
        return app(SiteDesignService::class);
    }

    private function presets(): ThemePresetLibrary
    {
        return app(ThemePresetLibrary::class);
    }

    private function actor(): User
    {
        /** @var User */
        return Auth::user();
    }
}
