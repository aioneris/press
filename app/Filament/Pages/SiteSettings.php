<?php

namespace App\Filament\Pages;

use App\Actions\Settings\UpdateSettings;
use App\Filament\Concerns\HasSecretInputs;
use App\Livewire\Admin\UpdatesPanel;
use App\Models\Page as WebsitePage;
use App\Models\Setting;
use App\Monitoring\Zinalog\Delivery;
use App\Monitoring\Zinalog\Zinalog;
use App\Monitoring\Zinalog\ZinalogSettings;
use App\Services\Analytics\AnalyticsIntegrations;
use App\Services\Audit\AuditLogger;
use App\Services\Mail\MailDeliveryTest;
use App\Services\Media\MediaStorage;
use App\Services\Newsletter\NewsletterSubscriptions;
use App\Services\Updates\UpdateManager;
use App\Services\Website\Homepage;
use App\Services\Website\SiteInfo;
use App\Support\Features;
use App\Support\SiteLanguages;
use DateTimeZone;
use Filament\Actions\Action as FormAction;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Grid;
use Filament\Schemas\Components\Livewire as EmbeddedLivewire;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\WithFileUploads;

/**
 * Filament page for managing application settings.
 */
class SiteSettings extends Page implements HasForms
{
    use HasSecretInputs, InteractsWithForms, WithFileUploads;

    /**
     * Form data state.
     */
    public array $data = [];

    protected static string|\BackedEnum|null $navigationIcon = 'heroicon-o-cog-6-tooth';

    protected string $view = 'filament.pages.site-settings';

    protected static ?string $slug = 'settings';

    protected static ?int $navigationSort = 9999;

    private const SOURCE_URL_RULES = ['nullable', 'string', 'max:2048', 'url:https,http'];

    /**
     * Write-only: the page says whether one is saved, and never sends it to
     * the browser. Leaving the field empty keeps the saved value.
     */
    private const SECRETS = [
        'captcha.turnstile.secret_key',
        'social.github.client_secret',
        'social.google.client_secret',
        'email.mailgun.api_key',
        'email.resend.api_key',
        'email.postmark.api_key',
        'email.cloudflare.api_token',
        'payments.stripe.secret_key',
        'payments.stripe.webhook_secret',
        'payments.paystack.secret_key',
        'storage.secret',
        ZinalogSettings::API_KEY,
    ];

    /** this flag drives your button-disabled checks */
    public bool $uploading = false;

    /**
     * Check user permission to access the page.
     */
    public static function canAccess(array $parameters = []): bool
    {
        return Auth::check() && Gate::forUser(Auth::user())->allows('modify', Setting::class);
    }

    /**
     * Whoever controls the email provider, social sign-in or storage can read
     * sign-in links and become a super admin, so those tabs are theirs alone.
     */
    public static function canManageCredentials(): bool
    {
        return Auth::check() && Gate::forUser(Auth::user())->allows('manageCredentials', Setting::class);
    }

    public static function getNavigationGroup(): ?string
    {
        return __('message.system_group');
    }

    public static function getNavigationLabel(): string
    {
        return __('message.site_settings_title');
    }

    /**
     * A red "Update" badge (and glow, theme.css) for super admins when a
     * newer release is waiting. Cache only: never calls GitHub.
     */
    public static function getNavigationBadge(): ?string
    {
        return UpdatesPanel::canAccess() && app(UpdateManager::class)->updateWaiting() ? 'Update' : null;
    }

    public static function getNavigationBadgeColor(): ?string
    {
        return 'danger';
    }

    public static function getNavigationBadgeTooltip(): ?string
    {
        return 'A new release is ready to install';
    }

    /**
     * Initialize settings form with values from database.
     */
    public function mount(): void
    {
        $payload = [];

        foreach (Setting::all() as $setting) {
            $decrypted = $setting->value;

            // booleans need to be cast back
            if ($setting->type === 'boolean') {
                $decrypted = filter_var($decrypted, FILTER_VALIDATE_BOOLEAN);
            }

            Arr::set($payload, $setting->key, $decrypted);
        }

        // Show the effective value of modules that have no stored setting
        // yet, so saving the form never silently switches them off.
        foreach (Features::defaults() as $key => $default) {
            if (! Arr::has($payload, $key)) {
                Arr::set($payload, $key, $default);
            }
        }

        // Settings that default to on must show as on until first saved.
        foreach ([NewsletterSubscriptions::DOUBLE_OPT_IN, AnalyticsIntegrations::CONSENT_REQUIRED, Features::PASSWORD_LOGIN] as $key) {
            if (! Arr::has($payload, $key)) {
                Arr::set($payload, $key, true);
            }
        }

        if (! Arr::has($payload, AnalyticsIntegrations::PROVIDER)) {
            Arr::set($payload, AnalyticsIntegrations::PROVIDER, 'none');
        }

        // Storage, payment and logging settings added after the site was installed
        // start from their defaults (provider, billing currency, level).
        foreach (['storageSettings', 'paymentGateways', 'loggingSettings'] as $group) {
            foreach ((array) config("site-defaults.{$group}", []) as $key => $default) {
                if (! Arr::has($payload, $key) && is_array($default) && array_key_exists('value', $default)) {
                    Arr::set($payload, $key, $default['value']);
                }
            }
        }

        // Only what this form shows the user: the settings table also holds
        // secrets and values that belong to other pages.
        $shown = [];

        foreach ($this->getSchema('form')?->getFlatFields(withHidden: true) ?? [] as $field) {
            $key = Str::after($field->getStatePath(), 'data.');

            if (! $this->belongsToCredentials($key)) {
                Arr::set($shown, $key, in_array($key, self::SECRETS, true) ? '' : Arr::get($payload, $key));
            }
        }

        // fill Filament’s form
        $this->form->fill([
            'data' => $shown,
        ]);
    }

    protected function getFormSchema(): array
    {
        return [
            Tabs::make('SettingsTabs')
                ->statePath('data')
                ->tabs([
                    Tab::make('Site')->label(__('message.site_tab'))
                        ->schema([
                            Section::make('Information')
                                ->collapsible()
                                ->icon('heroicon-o-information-circle')
                                ->collapsed()
                                ->columns(2)
                                ->schema([
                                    TextInput::make('site.name')
                                        ->required()
                                        ->rules(['required', 'max:255'])
                                        ->label(__('message.site_name')),

                                    TextInput::make('site.url')
                                        ->rules([
                                            'required',
                                            'max:255',
                                            'regex:/^([a-zA-Z0-9-]+\.)+[a-zA-Z]{2,}$/',
                                            'not_regex:/http[s]?:\/\//',
                                            'not_regex:/\//',
                                        ])
                                        ->placeholder('pressbyc.com')
                                        ->label(__('message.site_url')),

                                    TextInput::make('site.description')
                                        ->required()
                                        ->rules(['required', 'max:255'])
                                        ->placeholder('A brief description of your site')
                                        ->label(__('message.site_description'))
                                        ->columnSpanFull(),
                                ])->heading(__('message.information_section')),
                            Section::make('Logo')
                                ->collapsible()
                                ->icon('heroicon-o-camera')
                                ->collapsed()
                                ->columns(2)
                                ->schema([
                                    FileUpload::make('site.logo')
                                        ->uploadingMessage('Uploading logo...')
                                        ->disk('public')
                                        ->previewable()
                                        ->directory('logos')
                                        ->visibility('public')
                                        ->multiple(false)
                                        ->label(__('message.site_logo'))
                                        ->maxSize(1024)
                                        ->image()
                                        ->live()
                                        ->imageEditor()
                                        ->imageEditorAspectRatioOptions([
                                            '16:9',
                                            '4:3',
                                            '1:1',
                                        ])
                                        ->reactive()
                                        ->nullable(),
                                    FileUpload::make('site.logo_dark')
                                        ->uploadingMessage('Uploading logo...')
                                        ->disk('public')
                                        ->previewable()
                                        ->directory('logos')
                                        ->visibility('public')
                                        ->multiple(false)
                                        ->label('Logo for dark mode')
                                        ->helperText('Optional. Shown instead of the logo while visitors use dark mode.')
                                        ->maxSize(1024)
                                        ->image()
                                        ->imageEditor()
                                        ->imageEditorAspectRatioOptions([
                                            '16:9',
                                            '4:3',
                                            '1:1',
                                        ])
                                        ->nullable(),
                                ])->heading(__('message.logo_section')),
                            Section::make('Miscellaneous')
                                ->heading(__('message.miscellaneous_section'))
                                ->collapsible()
                                ->icon('heroicon-o-cog-6-tooth')
                                ->collapsed()
                                ->columns(2)
                                ->schema([
                                    Select::make('site.timezone')
                                        ->label(__('message.site_timezone'))
                                        ->options(array_combine(
                                            DateTimeZone::listIdentifiers(),
                                            DateTimeZone::listIdentifiers()
                                        ))
                                        ->searchable()
                                        ->required(),
                                    Select::make('site.language')
                                        ->label(__('message.site_language'))
                                        ->options(SiteLanguages::OPTIONS)
                                        ->searchable()
                                        ->required(),
                                    TextInput::make(SiteInfo::SOURCE_URL)
                                        ->label(__('message.source_url'))
                                        ->helperText(__('message.source_url_helper'))
                                        ->placeholder(SiteInfo::officialSourceUrl())
                                        ->rules(self::SOURCE_URL_RULES)
                                        ->columnSpanFull(),
                                ]),
                            Section::make('Maintenance')
                                ->icon('heroicon-o-wrench-screwdriver')
                                ->description('Pause the site for visitors while you work on it.')
                                ->collapsible()
                                ->collapsed()
                                ->columns(1)
                                ->schema([
                                    Toggle::make('features.maintenance_mode')
                                        ->label(__('message.maintenance_mode'))
                                        ->helperText('Visitors see the maintenance page. Sign-in, the admin panel and staff with bypass access still work.')
                                        ->live(),
                                    Textarea::make(Features::MAINTENANCE_MESSAGE)
                                        ->label('Message at the top of every page')
                                        ->rows(2)
                                        ->maxLength(300)
                                        ->placeholder('We are doing some maintenance. The site will be back shortly.'),
                                ]),
                        ])->icon('heroicon-o-clipboard-document-check'),
                    Tab::make('Website')->label(__('message.website_tab'))
                        ->schema([
                            Section::make(__('message.homepage_section'))
                                ->icon('heroicon-o-home')
                                ->schema([
                                    Select::make('site.homepage_page_id')
                                        ->label(__('message.homepage_page'))
                                        ->helperText(__('message.homepage_page_help'))
                                        ->placeholder(__('message.homepage_starter'))
                                        ->options(fn () => app(Homepage::class)->options())
                                        ->in(fn () => array_keys(app(Homepage::class)->options()))
                                        ->searchable()
                                        ->nullable(),
                                ]),
                            Section::make(__('message.blog_section'))
                                ->icon('heroicon-o-newspaper')
                                ->columns(2)
                                ->schema([
                                    Select::make('blog.layout')
                                        ->label(__('message.blog_layout'))
                                        ->options([
                                            'grid' => __('message.blog_layout_grid'),
                                            'list' => __('message.blog_layout_list'),
                                        ])
                                        ->default('grid')
                                        ->selectablePlaceholder(false),
                                    TextInput::make('blog.posts_per_page')
                                        ->label(__('message.blog_posts_per_page'))
                                        ->numeric()
                                        ->integer()
                                        ->minValue(1)
                                        ->maxValue(48)
                                        ->default(9),
                                ]),
                            Section::make('Newsletter')
                                ->icon('heroicon-o-at-symbol')
                                ->description('Sign-ups from newsletter forms, listed under Components › Subscribers.')
                                ->collapsible()
                                ->collapsed()
                                ->schema([
                                    Toggle::make(NewsletterSubscriptions::DOUBLE_OPT_IN)
                                        ->label('Ask new subscribers to confirm by email')
                                        ->helperText('Recommended: only confirmed addresses count as subscribed.')
                                        ->default(true),
                                ]),
                            Section::make('Analytics and privacy')
                                ->icon('heroicon-o-chart-bar-square')
                                ->description('Optional outside analytics, and the consent banner shown before it loads.')
                                ->columns(2)
                                ->collapsible()
                                ->collapsed()
                                ->schema([
                                    Select::make(AnalyticsIntegrations::PROVIDER)
                                        ->label('Analytics service')
                                        ->options(AnalyticsIntegrations::PROVIDERS)
                                        ->default('none')
                                        ->selectablePlaceholder(false)
                                        ->live()
                                        ->helperText('Built-in page view counting is under Features. Script code cannot be pasted here.')
                                        ->columnSpanFull(),
                                    TextInput::make('analytics.google.measurement_id')
                                        ->label('Measurement ID')
                                        ->placeholder('G-XXXXXXXXXX')
                                        ->regex(AnalyticsIntegrations::PATTERNS['analytics.google.measurement_id'])
                                        ->required(fn (Get $get) => $get(AnalyticsIntegrations::PROVIDER) === 'google')
                                        ->visible(fn (Get $get) => $get(AnalyticsIntegrations::PROVIDER) === 'google'),
                                    TextInput::make('analytics.plausible.domain')
                                        ->label('Site domain')
                                        ->placeholder('example.com')
                                        ->regex(AnalyticsIntegrations::PATTERNS['analytics.plausible.domain'])
                                        ->required(fn (Get $get) => $get(AnalyticsIntegrations::PROVIDER) === 'plausible')
                                        ->visible(fn (Get $get) => $get(AnalyticsIntegrations::PROVIDER) === 'plausible'),
                                    TextInput::make('analytics.plausible.host')
                                        ->label('Plausible server')
                                        ->placeholder('plausible.io')
                                        ->helperText('Only if you host Plausible yourself.')
                                        ->regex(AnalyticsIntegrations::PATTERNS['analytics.plausible.host'])
                                        ->visible(fn (Get $get) => $get(AnalyticsIntegrations::PROVIDER) === 'plausible'),
                                    TextInput::make('analytics.umami.website_id')
                                        ->label('Website ID')
                                        ->placeholder('xxxxxxxx-xxxx-xxxx-xxxx-xxxxxxxxxxxx')
                                        ->regex(AnalyticsIntegrations::PATTERNS['analytics.umami.website_id'])
                                        ->required(fn (Get $get) => $get(AnalyticsIntegrations::PROVIDER) === 'umami')
                                        ->visible(fn (Get $get) => $get(AnalyticsIntegrations::PROVIDER) === 'umami'),
                                    TextInput::make('analytics.umami.host')
                                        ->label('Umami server')
                                        ->placeholder('cloud.umami.is')
                                        ->helperText('Only if you host Umami yourself.')
                                        ->regex(AnalyticsIntegrations::PATTERNS['analytics.umami.host'])
                                        ->visible(fn (Get $get) => $get(AnalyticsIntegrations::PROVIDER) === 'umami'),
                                    TextInput::make('analytics.matomo.url')
                                        ->label('Matomo address')
                                        ->placeholder('https://analytics.example.com/')
                                        ->helperText('Starts with https:// and ends with /.')
                                        ->regex(AnalyticsIntegrations::PATTERNS['analytics.matomo.url'])
                                        ->required(fn (Get $get) => $get(AnalyticsIntegrations::PROVIDER) === 'matomo')
                                        ->visible(fn (Get $get) => $get(AnalyticsIntegrations::PROVIDER) === 'matomo'),
                                    TextInput::make('analytics.matomo.site_id')
                                        ->label('Site ID')
                                        ->placeholder('1')
                                        ->regex(AnalyticsIntegrations::PATTERNS['analytics.matomo.site_id'])
                                        ->required(fn (Get $get) => $get(AnalyticsIntegrations::PROVIDER) === 'matomo')
                                        ->visible(fn (Get $get) => $get(AnalyticsIntegrations::PROVIDER) === 'matomo'),
                                    Toggle::make(AnalyticsIntegrations::CONSENT_REQUIRED)
                                        ->label('Ask visitors before loading analytics')
                                        ->helperText('Nothing loads until a visitor accepts; they can change their mind from the footer. This helps, but does not by itself make the site legally compliant.')
                                        ->default(true)
                                        ->columnSpanFull(),
                                    Textarea::make(AnalyticsIntegrations::BANNER_TEXT)
                                        ->label('Banner message')
                                        ->placeholder('We would like to use analytics to see how our website is used. Is that OK?')
                                        ->maxLength(300)
                                        ->rows(2)
                                        ->columnSpanFull(),
                                    Select::make(AnalyticsIntegrations::POLICY_PAGE)
                                        ->label('Privacy policy page')
                                        ->options(fn () => $this->publishedPages())
                                        ->searchable()
                                        ->nullable(),
                                    Select::make(AnalyticsIntegrations::COOKIE_PAGE)
                                        ->label('Cookie policy page')
                                        ->options(fn () => $this->publishedPages())
                                        ->searchable()
                                        ->nullable(),
                                ]),
                            Section::make('Spam protection')
                                ->icon('heroicon-o-shield-check')
                                ->description('Optional Cloudflare Turnstile check for forms that turn it on.')
                                ->columns(2)
                                ->collapsible()
                                ->collapsed()
                                ->schema([
                                    TextInput::make('captcha.turnstile.site_key')
                                        ->label('Turnstile site key')
                                        ->maxLength(200),
                                    self::secretInput('captcha.turnstile.secret_key')
                                        ->label('Turnstile secret key')
                                        ->maxLength(200),
                                ]),
                        ])->icon('heroicon-o-globe-alt'),
                    Tab::make('Logins')->label(__('message.logins_tab'))
                        ->schema([
                            Section::make('Sign-in and registration')
                                ->icon('heroicon-o-key')
                                ->description('Choose how people sign in and join. Everything here is on one page: /login (the old /register link opens its Create account tab).')
                                ->collapsible()
                                ->columns(2)
                                ->schema([
                                    self::moduleToggle('features.member_accounts')
                                        ->label(__('message.enable_member_accounts'))
                                        ->helperText(__('message.member_accounts_helper'))
                                        ->live(),
                                    Toggle::make(Features::PASSWORD_LOGIN)
                                        ->label('Sign in with a password')
                                        ->helperText(fn () => Features::mailConfigured()
                                            ? 'Turn off to sign in with emailed codes only. Needs "Sign in with a code sent by email".'
                                            : 'Stays on until email can be sent: add an email provider under Email Clients first.')
                                        ->live(),
                                    self::moduleToggle(Features::MAGIC_LINK)
                                        ->label('Sign in with a code sent by email')
                                        ->helperText(fn () => Features::mailConfigured()
                                            ? 'A 6-digit code and a one-click link, for signing in and for new accounts.'
                                            : 'Not available yet: email cannot be sent. Choose an email provider under Email Clients and turn on email sending.')
                                        ->live(),
                                    self::moduleToggle('features.social_login')
                                        ->label(__('message.enable_social_login'))
                                        ->helperText(__('message.social_login_helper'))
                                        ->visible(fn () => self::canManageCredentials()),
                                    Toggle::make('features.enable_two_factor_auth')
                                        ->label(__('message.enable_two_factor_auth')),
                                    self::moduleToggle('features.enable_registration')
                                        ->label('Let people create accounts')
                                        ->disabled(fn (Get $get) => ! $get('features.member_accounts') || ! Features::entitledSetting('features.enable_registration'))
                                        ->live(),
                                    Toggle::make(Features::REGISTRATION_APPROVAL)
                                        ->label('New accounts join a waiting list')
                                        ->helperText('New accounts cannot sign in until you approve them under Users (filter: Waiting list). They get an email when approved.')
                                        ->visible(fn (Get $get) => (bool) $get('features.enable_registration')),
                                ]),
                            // Whoever sets these keys can sign in as anyone.
                            Section::make('Github')
                                ->icon('heroicon-o-code-bracket')
                                ->heading(__('message.github_section'))
                                ->collapsible()
                                ->collapsed()
                                ->columns(3)
                                ->schema([
                                    TextInput::make('social.github.client_id')
                                        ->label(__('message.client_id')),
                                    self::secretInput('social.github.client_secret')
                                        ->label('Client Secret'),
                                    TextInput::make('social.github.redirect_uri')
                                        ->label(__('message.redirect_uri')),
                                ])
                                ->visible(fn () => self::canManageCredentials()),
                            Section::make('Google')
                                ->icon('heroicon-o-magnifying-glass')
                                ->collapsible()
                                ->collapsed()
                                ->columns(3)
                                ->schema([
                                    TextInput::make('social.google.client_id')
                                        ->label(__('message.client_id')),
                                    self::secretInput('social.google.client_secret')
                                        ->label('Client Secret'),
                                    TextInput::make('social.google.redirect_uri')
                                        ->label(__('message.redirect_uri')),
                                ])
                                ->visible(fn () => self::canManageCredentials()),
                        ])->icon('heroicon-o-lock-closed'),
                    Tab::make('Features')
                        ->label(__('message.features_tab'))
                        ->schema([
                            Grid::make(['default' => 1, 'md' => 2])
                                ->extraAttributes(['class' => 'cp-switches'])
                                ->schema([
                                    self::moduleToggle('features.billing')
                                        ->label(__('message.enable_billing'))
                                        ->helperText(__('message.billing_toggle_helper')),
                                    self::moduleToggle('features.blog')
                                        ->label(__('message.enable_blog'))
                                        ->helperText(__('message.blog_toggle_helper')),
                                    self::moduleToggle('features.newsletter')
                                        ->label(__('message.enable_newsletter'))
                                        ->helperText(__('message.newsletter_toggle_helper')),
                                    self::moduleToggle('features.contact_forms')
                                        ->label(__('message.enable_contact_forms'))
                                        ->helperText(__('message.contact_forms_toggle_helper')),
                                    self::moduleToggle('features.comments')
                                        ->label('Comments on posts')
                                        ->helperText('Off hides comments on every post. Each post can also turn them off.'),
                                    self::moduleToggle(Features::COLLECTIONS)
                                        ->label('Collections')
                                        ->helperText('Structured content with its own fields, such as properties, jobs or courses. Off hides its pages and lists, and keeps everything in them.'),
                                    self::moduleToggle(Features::APPS)
                                        ->label('Apps')
                                        ->helperText('Members sign in and work with collections: applications, bookings or jobs they post. Needs Collections and member accounts. They get an account page at /account. Off closes every app page and form, and keeps the data.'),
                                    self::moduleToggle('features.public_search')
                                        ->label(__('message.enable_public_search'))
                                        ->helperText(__('message.public_search_toggle_helper')),
                                    self::moduleToggle('features.dark_mode')
                                        ->label(__('message.enable_dark_mode'))
                                        ->helperText(__('message.dark_mode_toggle_helper')),
                                    self::moduleToggle('features.analytics')
                                        ->label(__('message.enable_analytics'))
                                        ->helperText(__('message.analytics_helper')),
                                ]),
                        ])->icon('heroicon-o-battery-50'),
                    Tab::make('Email Clients')
                        ->label(__('message.email_clients_tab'))
                        ->schema([
                            Grid::make(['default' => 1, 'md' => 2])
                                ->extraAttributes(['class' => 'cp-switches'])
                                ->schema([
                                    Toggle::make('features.email_sending')
                                        ->label(__('message.email_sending'))
                                        ->helperText('Off: the server’s own mail settings are used.'),
                                    Toggle::make(Features::EMAIL_VERIFICATION)
                                        ->label(__('message.enable_email_verification'))
                                        // Locked until a test email has arrived, so broken email cannot lock people out.
                                        ->disabled(fn () => ! app(MailDeliveryTest::class)->passed())
                                        ->hintIcon(fn () => app(MailDeliveryTest::class)->passed() ? null : 'heroicon-o-lock-closed')
                                        ->helperText(fn () => match (true) {
                                            app(MailDeliveryTest::class)->passed() => 'New accounts confirm their email address first.',
                                            app(MailDeliveryTest::class)->outdated() => 'Paused: the email settings changed. Send a new test email.',
                                            default => 'Send a test email below to unlock this.',
                                        }),
                                ]),
                            Select::make('email.client_name')
                                ->label(__('message.email_client_name'))
                                ->options([
                                    'resend' => 'Resend',
                                    'postmark' => 'Postmark',
                                    'mailgun' => 'Mailgun',
                                    'cloudflare' => 'Cloudflare Email (sending)',
                                    'log' => 'Log [development only]',
                                ])
                                ->reactive()
                                ->afterStateHydrated(function (?string $state, callable $set) {
                                    if (blank($state)) {
                                        $set('email.client_name', 'resend');
                                    }
                                }),
                            TextInput::make('email.from.address')
                                ->label(__('message.from_address'))
                                ->default('no-reply@yourdomain.com'),
                            Section::make('Mailgun')
                                ->icon('heroicon-o-envelope')
                                ->collapsible()
                                ->collapsed()
                                ->columns(2)
                                ->schema([
                                    self::secretInput('email.mailgun.api_key')
                                        ->label(__('message.mailgun_api_key')),
                                    TextInput::make('email.mailgun.endpoint')
                                        ->label(__('message.mailgun_endpoint')),
                                ])->visible(fn ($get) => $get('email.client_name') === 'mailgun'),
                            Section::make('Resend')
                                ->icon('heroicon-o-paper-airplane')
                                ->collapsible()
                                ->collapsed()
                                ->schema([
                                    self::secretInput('email.resend.api_key')
                                        ->label(__('message.resend_api_key')),
                                ])->visible(fn ($get) => $get('email.client_name') === 'resend'),
                            Section::make('Postmark')
                                ->icon('heroicon-o-envelope-open')
                                ->collapsible()
                                ->collapsed()
                                ->columns(2)
                                ->schema([
                                    self::secretInput('email.postmark.api_key')
                                        ->label(__('message.postmark_api_key')),
                                ])->visible(fn ($get) => $get('email.client_name') === 'postmark'),
                            Section::make('Cloudflare Email')
                                ->icon('heroicon-o-cloud')
                                ->description('Sends through Cloudflare Email Sending. The From address must use a domain set up for sending in Cloudflare.')
                                ->collapsible()
                                ->columns(2)
                                ->schema([
                                    TextInput::make('email.cloudflare.account_id')
                                        ->label('Account ID')
                                        ->helperText('Cloudflare dashboard › your account › Account ID.'),
                                    self::secretInput('email.cloudflare.api_token')
                                        ->label('API token')
                                        ->helperText('A token with the "Email Sending: Edit" permission.'),
                                ])->visible(fn ($get) => $get('email.client_name') === 'cloudflare'),
                            Section::make('Test email')
                                ->icon('heroicon-o-check-badge')
                                ->description('Sends a code to your own address using the saved settings. Save any changes first. Email verification stays locked until a test passes.')
                                ->schema([
                                    Text::make(fn () => match (true) {
                                        app(MailDeliveryTest::class)->passed() => 'Tested: email arrives with the current settings.',
                                        app(MailDeliveryTest::class)->outdated() => 'The settings changed since the last test. Test again.',
                                        default => 'Not tested yet.',
                                    }),
                                    Actions::make([
                                        FormAction::make('sendTestEmail')
                                            ->label('Send test email')
                                            ->icon('heroicon-m-paper-airplane')
                                            ->color('gray')
                                            ->action(fn () => $this->sendTestEmail()),
                                        FormAction::make('confirmTestEmail')
                                            ->label('Enter code')
                                            ->icon('heroicon-m-key')
                                            ->visible(fn () => app(MailDeliveryTest::class)->pending(Auth::user()))
                                            ->modalHeading('Enter the code from the test email')
                                            ->modalSubmitActionLabel('Confirm')
                                            ->schema([
                                                TextInput::make('code')
                                                    ->label('Code')
                                                    ->required()
                                                    ->length(6)
                                                    ->numeric(),
                                            ])
                                            ->action(fn (array $data) => $this->confirmTestEmail((string) $data['code'])),
                                    ]),
                                ]),

                        ])->icon('heroicon-o-envelope')->visible(fn () => self::canManageCredentials()),
                    Tab::make('Payment Gateways')
                        ->label(__('message.payment_gateways_tab'))
                        ->schema([
                            Section::make(__('message.billing_currency_section'))
                                ->icon('heroicon-o-currency-dollar')
                                ->description(__('message.billing_currency_helper'))
                                ->schema([
                                    Select::make('payments.currency')
                                        ->label(__('message.billing_currency'))
                                        ->options([
                                            'USD' => 'USD: US dollar',
                                            'NGN' => 'NGN: Nigerian naira',
                                            'GHS' => 'GHS: Ghanaian cedi',
                                            'KES' => 'KES: Kenyan shilling',
                                            'ZAR' => 'ZAR: South African rand',
                                            'XOF' => 'XOF: West African CFA franc',
                                            'EUR' => 'EUR: Euro',
                                            'GBP' => 'GBP: Pound sterling',
                                            'CAD' => 'CAD: Canadian dollar',
                                            'AUD' => 'AUD: Australian dollar',
                                        ])
                                        ->default('USD')
                                        ->selectablePlaceholder(false),
                                ]),
                            Section::make('Stripe')
                                ->icon('heroicon-o-credit-card')
                                ->description(__('message.stripe_section_helper'))
                                ->collapsible()
                                ->collapsed()
                                ->columns(2)
                                ->schema([
                                    Toggle::make('payments.stripe.enabled')
                                        ->label(__('message.enable_stripe'))
                                        ->columnSpanFull(),
                                    TextInput::make('payments.stripe.public_key')
                                        ->label(__('message.stripe_public_key'))
                                        ->placeholder('pk_live_…'),
                                    self::secretInput('payments.stripe.secret_key', 'sk_live_…')
                                        ->label(__('message.stripe_secret_key')),
                                    self::secretInput('payments.stripe.webhook_secret', 'whsec_…')
                                        ->label(__('message.stripe_webhook_secret'))
                                        ->helperText(fn () => __('message.webhook_url_helper', ['url' => url('/webhooks/stripe')]))
                                        ->columnSpanFull(),
                                ]),
                            Section::make('Paystack')
                                ->icon('heroicon-o-building-library')
                                ->description(__('message.paystack_section_helper'))
                                ->collapsible()
                                ->collapsed()
                                ->columns(2)
                                ->schema([
                                    Toggle::make('payments.paystack.enabled')
                                        ->label(__('message.enable_paystack'))
                                        ->columnSpanFull(),
                                    TextInput::make('payments.paystack.public_key')
                                        ->label(__('message.paystack_public_key'))
                                        ->placeholder('pk_live_…'),
                                    self::secretInput('payments.paystack.secret_key', 'sk_live_…')
                                        ->label(__('message.paystack_secret_key'))
                                        ->helperText(fn () => __('message.webhook_url_helper', ['url' => url('/webhooks/paystack')])),
                                ]),
                        ])->icon('heroicon-o-banknotes')->visible(fn () => self::canManageCredentials()),
                    Tab::make('Storage')->label(__('message.storage_tab'))
                        ->schema([
                            Section::make(__('message.storage_uploads_section'))
                                ->icon('heroicon-o-server-stack')
                                ->description(__('message.storage_uploads_helper'))
                                ->schema([
                                    Toggle::make('storage.cloud_enabled')
                                        ->label(__('message.storage_cloud_enabled'))
                                        ->helperText(fn () => app(MediaStorage::class)->active()
                                            ? __('message.storage_now_cloud')
                                            : __('message.storage_now_server'))
                                        ->live(),
                                ]),
                            Section::make(__('message.storage_bucket_section'))
                                ->icon('heroicon-o-cloud-arrow-up')
                                ->description(__('message.storage_bucket_helper'))
                                ->collapsible()
                                ->collapsed()
                                ->columns(2)
                                ->schema([
                                    Select::make('storage.provider')
                                        ->label(__('message.storage_provider'))
                                        ->options(MediaStorage::PROVIDERS)
                                        ->default('r2')
                                        ->selectablePlaceholder(false)
                                        ->live(),
                                    TextInput::make('storage.r2_account_id')
                                        ->label(__('message.storage_r2_account'))
                                        ->helperText(__('message.storage_r2_account_helper'))
                                        ->regex('/^[A-Fa-f0-9]{32}$/')
                                        ->visible(fn (Get $get) => $get('storage.provider') === 'r2')
                                        ->required(fn (Get $get) => (bool) $get('storage.cloud_enabled')),
                                    TextInput::make('storage.region')
                                        ->label(__('message.storage_region'))
                                        ->placeholder('us-east-1')
                                        ->maxLength(40)
                                        ->visible(fn (Get $get) => $get('storage.provider') !== 'r2'),
                                    TextInput::make('storage.bucket')
                                        ->label(__('message.storage_bucket'))
                                        ->placeholder('my-site-media')
                                        ->maxLength(63)
                                        ->columnSpan(fn (Get $get) => $get('storage.provider') === 'custom' ? 1 : 'full')
                                        ->required(fn (Get $get) => (bool) $get('storage.cloud_enabled')),
                                    TextInput::make('storage.endpoint')
                                        ->label(__('message.storage_endpoint'))
                                        ->helperText(__('message.storage_endpoint_helper'))
                                        ->placeholder('https://nyc3.digitaloceanspaces.com')
                                        ->url()
                                        ->visible(fn (Get $get) => $get('storage.provider') === 'custom')
                                        ->required(fn (Get $get) => (bool) $get('storage.cloud_enabled')),
                                    TextInput::make('storage.key')
                                        ->label(__('message.storage_key'))
                                        ->required(fn (Get $get) => (bool) $get('storage.cloud_enabled')),
                                    self::secretInput('storage.secret')
                                        ->label(__('message.storage_secret'))
                                        ->required(fn (Get $get) => (bool) $get('storage.cloud_enabled') && ! self::isSaved('storage.secret')),
                                    TextInput::make('storage.public_url')
                                        ->label(__('message.storage_public_url'))
                                        ->helperText(fn (Get $get) => $get('storage.provider') === 'r2'
                                            ? __('message.storage_public_url_r2_helper')
                                            : __('message.storage_public_url_helper'))
                                        ->placeholder(fn (Get $get) => $get('storage.provider') === 'r2' ? 'https://media.example.com' : 'https://cdn.example.com')
                                        ->url()
                                        ->required(fn (Get $get) => (bool) $get('storage.cloud_enabled') && $get('storage.provider') === 'r2')
                                        ->columnSpanFull(),
                                    Toggle::make('storage.path_style')
                                        ->label(__('message.storage_path_style'))
                                        ->helperText(__('message.storage_path_style_helper'))
                                        ->visible(fn (Get $get) => $get('storage.provider') === 'custom')
                                        ->columnSpanFull(),
                                    Actions::make([
                                        FormAction::make('testStorage')
                                            ->label(__('message.storage_test'))
                                            ->icon('heroicon-m-signal')
                                            ->color('gray')
                                            ->action(fn () => $this->testStorage()),
                                    ])->columnSpanFull(),
                                ]),
                        ])->icon('heroicon-o-cloud')->visible(fn () => self::canManageCredentials()),
                    Tab::make('Logging')->label(__('message.logging_tab'))
                        ->schema([
                            Section::make('Zinalog')
                                ->icon('heroicon-o-bug-ant')
                                ->description(__('message.zinalog_helper'))
                                ->columns(2)
                                ->schema([
                                    Toggle::make(ZinalogSettings::ENABLED)
                                        ->label(__('message.zinalog_enabled'))
                                        ->helperText(__('message.zinalog_enabled_helper'))
                                        ->live()
                                        ->columnSpanFull(),
                                    TextInput::make(ZinalogSettings::URL)
                                        ->label(__('message.zinalog_url'))
                                        ->helperText(__('message.zinalog_url_helper'))
                                        ->placeholder('https://zinalog.example.com')
                                        ->rule('url:http,https')
                                        ->maxLength(255)
                                        ->required(fn (Get $get) => (bool) $get(ZinalogSettings::ENABLED)),
                                    self::secretInput(ZinalogSettings::API_KEY)
                                        ->label(__('message.zinalog_api_key'))
                                        ->helperText(__('message.zinalog_api_key_helper'))
                                        ->maxLength(255)
                                        ->required(fn (Get $get) => (bool) $get(ZinalogSettings::ENABLED) && ! self::isSaved(ZinalogSettings::API_KEY)),
                                    TextInput::make(ZinalogSettings::SERVICE)
                                        ->label(__('message.zinalog_service'))
                                        ->helperText(__('message.zinalog_service_helper'))
                                        ->placeholder(fn () => ZinalogSettings::service(''))
                                        ->maxLength(100),
                                    Select::make(ZinalogSettings::LEVEL)
                                        ->label(__('message.zinalog_level'))
                                        ->options([
                                            'error' => __('message.zinalog_level_error'),
                                            'warning' => __('message.zinalog_level_warning'),
                                            'info' => __('message.zinalog_level_info'),
                                        ])
                                        ->selectablePlaceholder(false),
                                    Actions::make([
                                        FormAction::make('testZinalog')
                                            ->label(__('message.zinalog_test'))
                                            ->icon('heroicon-m-signal')
                                            ->color('gray')
                                            ->action(fn () => $this->testZinalog()),
                                    ])->columnSpanFull(),
                                ]),
                        ])->icon('heroicon-o-bug-ant')->visible(fn () => self::canManageCredentials()),
                    Tab::make('Updates')
                        ->icon('heroicon-o-arrow-up-circle')
                        ->badge(fn () => app(UpdateManager::class)->updateWaiting() ? 'New' : null)
                        ->badgeColor('danger')
                        ->visible(fn () => UpdatesPanel::canAccess())
                        ->extraAttributes(['data-cp-tab' => 'updates'])
                        ->schema([
                            // Loaded after the page: it asks GitHub for the latest release.
                            EmbeddedLivewire::make(UpdatesPanel::class)->key('updates-panel')->lazy(),
                        ]),
                ]),
            Actions::make([
                FormAction::make('save')
                    ->label(__('message.save_changes'))
                    ->icon('heroicon-m-check-circle')
                    ->requiresConfirmation()
                    ->action(function () {
                        try {
                            $this->submit();
                        } catch (ValidationException $e) {
                            $this->showProblems($e);

                            throw $e;
                        }
                    }),
            ])
                // Hidden on the Updates tab, which saves its own settings (theme.css).
                ->extraAttributes(['class' => 'cp-settings-save'])
                ->columnSpanFull(),
        ];
    }

    /**
     * Whether a setting is one only super admins may see and change.
     */
    private function belongsToCredentials(string $key): bool
    {
        return ! static::canManageCredentials()
            && (Str::startsWith($key, ['social.', 'email.', 'payments.', 'storage.', 'logging.']) || in_array($key, [Features::SOCIAL_LOGIN, Features::EMAIL_VERIFICATION, 'features.email_sending'], true));
    }

    /**
     * A module switch, locked with a note when the plan does not include it.
     */
    private static function moduleToggle(string $key): Toggle
    {
        $included = Features::entitledSetting($key);

        return Toggle::make($key)
            ->disabled(! $included)
            ->hint($included ? null : __('message.not_in_plan'))
            ->hintIcon($included ? null : 'heroicon-o-lock-closed');
    }

    /**
     * Published public pages, for the policy page choices.
     *
     * @return array<int, string>
     */
    private function publishedPages(): array
    {
        return WebsitePage::query()->listed()->with('publishedVersion')->orderBy('published_slug')->get()
            ->mapWithKeys(fn (WebsitePage $page) => [$page->getKey() => $page->publishedVersion?->get('title')." (/{$page->published_slug})"])
            ->all();
    }

    /**
     * Try the bucket details as currently entered (saved or not).
     */
    public function testStorage(): void
    {
        abort_unless(static::canManageCredentials(), 403);

        try {
            $storage = (array) ($this->data['storage'] ?? []);
            $storage['secret'] = ($storage['secret'] ?? '') ?: Setting::getValue('storage.secret');

            app(MediaStorage::class)->test($storage);
        } catch (\RuntimeException $e) {
            Notification::make()
                ->title(__('message.storage_test_failed'))
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('message.storage_test_passed'))
            ->success()
            ->send();
    }

    /**
     * Send a test error with the Zinalog details as currently entered (saved or not).
     */
    public function testZinalog(): void
    {
        abort_unless(static::canManageCredentials(), 403);

        $url = (string) Arr::get($this->data, ZinalogSettings::URL);
        $apiKey = (string) Arr::get($this->data, ZinalogSettings::API_KEY);

        // The saved key is only sent to the server it was saved for.
        if ($apiKey === '' && trim($url) === trim((string) Setting::getValue(ZinalogSettings::URL))) {
            $apiKey = (string) Setting::getValue(ZinalogSettings::API_KEY);
        }

        if (blank($apiKey) || ! Str::isUrl(trim($url), ['http', 'https'])) {
            Notification::make()->title(__('message.zinalog_test_incomplete'))->warning()->send();

            return;
        }

        [$outcome, $status, $refused] = app(Zinalog::class)->test($url, $apiKey, (string) Arr::get($this->data, ZinalogSettings::SERVICE));

        if ($outcome === Delivery::Logged) {
            Notification::make()
                ->title(__('message.zinalog_test_passed'))
                ->body(__('message.zinalog_test_passed_helper'))
                ->success()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('message.zinalog_test_failed'))
            ->body(match (true) {
                $refused === 'unknown' => __('message.zinalog_test_address_unknown'),
                $refused !== null => __('message.zinalog_test_address_refused', ['ip' => $refused]),
                $status === 403 => __('message.zinalog_test_forbidden'),
                $outcome === Delivery::Unauthorised => __('message.zinalog_test_unauthorised'),
                $outcome === Delivery::RateLimited => __('message.zinalog_test_rate_limited'),
                $outcome === Delivery::Unreachable => __('message.zinalog_test_unreachable'),
                default => __('message.zinalog_test_rejected', ['status' => $status]),
            })
            ->danger()
            ->send();
    }

    /**
     * Email a test code to the signed-in administrator with the saved mail settings.
     */
    public function sendTestEmail(): void
    {
        abort_unless(static::canManageCredentials(), 403);

        if ($this->hasUnsavedMailChanges()) {
            Notification::make()
                ->title('Save your email settings first')
                ->body('The test uses the saved settings, so save your changes and then send the test.')
                ->warning()
                ->send();

            return;
        }

        if (! Features::mailConfigured()) {
            Notification::make()
                ->title('Email is not set up')
                ->body('Choose an email provider, enter its details, turn on email sending at the top of this tab and save.')
                ->danger()
                ->send();

            return;
        }

        try {
            app(MailDeliveryTest::class)->send(Auth::user());
        } catch (\Throwable $e) {
            report($e);

            Notification::make()
                ->title('The test email could not be sent')
                ->body($e->getMessage())
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Test email sent to '.Auth::user()->email)
            ->body('Click "Enter code" and type the code from the email.')
            ->success()
            ->send();
    }

    public function confirmTestEmail(string $code): void
    {
        abort_unless(static::canManageCredentials(), 403);

        if (! app(MailDeliveryTest::class)->confirm(Auth::user(), $code)) {
            Notification::make()
                ->title('That code did not match')
                ->body('Check the latest test email, or send a new one. Codes stop working if the email settings change.')
                ->danger()
                ->send();

            return;
        }

        Notification::make()
            ->title('Email works')
            ->body('Email verification can now be turned on at the top of this tab.')
            ->success()
            ->send();
    }

    /**
     * Whether the email fields on the form differ from what is saved.
     */
    private function hasUnsavedMailChanges(): bool
    {
        $form = Arr::dot(['email' => $this->data['email'] ?? []]);
        $form['features.email_sending'] = $this->data['features']['email_sending'] ?? false;

        foreach ($form as $key => $value) {
            // An empty secret means "keep the saved one".
            if (in_array($key, self::SECRETS, true) && blank($value)) {
                continue;
            }

            $saved = Setting::getValue($key);

            if (is_bool($value) ? $value !== filter_var($saved, FILTER_VALIDATE_BOOLEAN) : (string) $value !== (string) $saved) {
                return true;
            }
        }

        return false;
    }

    /**
     * A field on any tab can stop the whole form from saving. Close the
     * confirmation, which would hide the form, and say what to correct; the
     * page then opens the tab and section of the first one.
     */
    private function showProblems(ValidationException $e): void
    {
        $this->unmountAction();

        $problems = collect($e->errors())->flatten()->unique()->values();

        Notification::make()
            ->title(__('message.settings_not_saved'))
            ->body(e($problems->take(5)->implode(' ')))
            ->danger()
            ->persistent()
            ->send();
    }

    /**
     * Save the form state to the settings table.
     */
    public function submit(): void
    {
        $this->validate();

        $state = $this->form->getState()['data'];

        foreach (self::SECRETS as $key) {
            if (blank(Arr::get($state, $key))) {
                Arr::forget($state, $key);
            }
        }

        $changed = app(UpdateSettings::class)->handle($state);

        foreach (self::SECRETS as $key) {
            if (Arr::has($this->data, $key)) {
                Arr::set($this->data, $key, '');
            }
        }

        if ($changed !== []) {
            // Which settings changed, never what they are.
            app(AuditLogger::class)->record('settings.updated', Auth::user(), null, ['changed' => $changed]);
        }

        Notification::make()
            ->title(__('message.settings_saved'))
            ->success()
            ->send();
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        if (isset($data['site']['favicon']) && ! str_starts_with($data['site']['favicon'], 'storage/')) {
            $data['site']['favicon'] = 'storage/'.$data['site']['favicon'];
        }

        if (isset($data['site']['logo']) && ! str_starts_with($data['site']['logo'], 'storage/')) {
            $data['site']['logo'] = 'storage/'.$data['site']['logo'];
        }

        return $data;
    }

    /**
     * Livewire validation rules must mirror the $data property keys.
     */
    public function rules(): array
    {
        $rules = [
            'data.site.name' => ['required', 'max:255'],
            'data.site.url' => ['required', 'max:255', 'regex:/^([a-zA-Z0-9-]+\.)+[a-zA-Z]{2,}$/', 'not_regex:/http[s]?:\/\//', 'not_regex:/\//'],
            'data.site.description' => ['required', 'max:255'],
            'data.site.timezone' => ['required'],
            'data.site.language' => ['required', Rule::in(SiteLanguages::codes())],
            'data.site.source_url' => self::SOURCE_URL_RULES,
            'data.site.logo' => ['nullable', 'image'],
            'data.site.logo_dark' => ['nullable', 'image'],
        ];

        return $rules;
    }
}
