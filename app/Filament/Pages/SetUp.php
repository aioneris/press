<?php

namespace App\Filament\Pages;

use App\Actions\Settings\UpdateSettings;
use App\Models\Setting;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use App\Services\Design\SiteDesignService;
use App\Services\Design\ThemePresets;
use App\Support\SiteLanguages;
use App\Support\StarterAccounts;
use App\Templates\StarterHomepage;
use App\Templates\StarterTemplates;
use App\Templates\TemplateInstaller;
use DateTimeZone;
use Filament\Actions\Action;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Radio;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Concerns\InteractsWithForms;
use Filament\Forms\Contracts\HasForms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Wizard;
use Filament\Schemas\Components\Wizard\Step;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\HtmlString;
use Illuminate\Validation\Rules\Password;

/**
 * First-run setup: website details, the administrator's own account, and a
 * starting point (a starter template or an empty site). Shown once, to a
 * super admin, after a fresh install; it is part of the signed-in admin,
 * so there is never a public installer, and it closes for good when done.
 *
 * @property-read Schema $form
 */
class SetUp extends Page implements HasForms
{
    use InteractsWithForms;

    /** Setting that is "false" only on a fresh install until setup is done. */
    public const SETTING = 'site.setup_completed';

    protected static ?string $slug = 'setup';

    protected static ?string $title = 'Set up your website';

    protected static bool $shouldRegisterNavigation = false;

    protected string $view = 'filament.pages.set-up';

    /** @var array<string, mixed>|null */
    public ?array $data = [];

    public static function pending(): bool
    {
        return ! Setting::getBooleanValue(self::SETTING, true);
    }

    public static function canAccess(): bool
    {
        $user = Auth::user();

        return $user instanceof User && $user->isSuperAdmin() && self::pending();
    }

    public function mount(): void
    {
        $user = $this->user();
        $siteName = (string) Setting::getValue('site.name', '');

        $this->form->fill([
            // The default name is the product's; a new owner names their own site.
            'site_name' => $siteName === 'Press by C' ? '' : $siteName,
            'description' => '',
            'language' => (string) Setting::getValue('site.language', 'en'),
            'timezone' => (string) Setting::getValue('site.timezone', 'UTC'),
            'name' => $user->name,
            'email' => StarterAccounts::isStarterEmail($user->email) ? '' : $user->email,
            'email_confirmation' => StarterAccounts::isStarterEmail($user->email) ? '' : $user->email,
            'template' => 'corporate',
            'preset' => $this->chosenTheme() ?? ThemePresets::DEFAULT,
            'homepage' => 'template',
        ]);
    }

    public function form(Schema $schema): Schema
    {
        // The starter homepage is already installed: it is the "keep" choice, not a template to pick.
        $templates = array_diff_key(app(StarterTemplates::class)->all(), ['starter' => true]);

        return $schema
            ->statePath('data')
            ->components([
                Wizard::make([
                    Step::make('Website')
                        ->icon('heroicon-o-globe-alt')
                        ->description('Name and language')
                        ->columns(2)
                        ->schema([
                            TextInput::make('site_name')->label('Website name')->required()->maxLength(255)->autofocus(),
                            TextInput::make('description')->label('Short description')->helperText('Used by search engines and link previews.')->required()->maxLength(255),
                            Select::make('language')->label('Language')->options(SiteLanguages::OPTIONS)->required()->in(SiteLanguages::codes()),
                            Select::make('timezone')->label('Timezone')->options(array_combine(DateTimeZone::listIdentifiers(), DateTimeZone::listIdentifiers()))->searchable()->required()->in(DateTimeZone::listIdentifiers()),
                            FileUpload::make('logo')
                                ->label('Logo')
                                ->helperText('Optional. You can add or change it later in Site Settings.')
                                ->image()
                                ->maxSize(1024)
                                ->disk('public')
                                ->directory('logos')
                                ->visibility('public')
                                ->columnSpanFull(),
                        ]),
                    Step::make('Your account')
                        ->icon('heroicon-o-user-circle')
                        ->description('Replace the starter sign-in')
                        ->columns(2)
                        ->schema([
                            TextInput::make('name')->label('Your name')->required()->maxLength(255)->columnSpanFull(),
                            TextInput::make('email')->label('Your email')->email()->required()->maxLength(255)
                                ->unique('users', 'email', ignorable: fn () => $this->user())
                                ->helperText('You sign in with this from now on.'),
                            // Password reset links go to this address, so a typo must not slip through.
                            TextInput::make('email_confirmation')->label('Repeat your email')->email()->required()
                                ->same('email')->dehydrated(false),
                            TextInput::make('password')
                                ->label('New password')
                                ->password()
                                ->revealable()
                                ->required(fn () => $this->user()->must_change_password || StarterAccounts::isStarterEmail($this->user()->email))
                                ->rule(Password::default())
                                ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                                    if (is_string($value) && Hash::check($value, (string) $this->user()->getAuthPassword())) {
                                        $fail(__('message.password_must_differ'));
                                    }
                                })
                                ->same('password_confirmation')
                                ->helperText('The starter password is public, so choose your own.'),
                            TextInput::make('password_confirmation')->label('Repeat the password')->password()->revealable()->dehydrated(false),
                            Text::make('The demo member sign-ins ('.implode(' and ', StarterAccounts::MEMBERS).') are removed, as their password is public.')
                                ->visible(fn () => StarterAccounts::unusedMembersExist())
                                ->columnSpanFull(),
                        ]),
                    Step::make('Starting point')
                        ->icon('heroicon-o-squares-2x2')
                        ->description('Template and look')
                        ->schema([
                            Radio::make('template')
                                ->label('What kind of website is it?')
                                ->options([...array_map(fn ($t) => $t->name(), $templates), 'blank' => 'Just the starter homepage'])
                                ->descriptions([...array_map(fn ($t) => $t->description(), $templates), 'blank' => 'Keep the homepage the site came with (Publish › Pages › Home) and add your own pages.'])
                                ->live()
                                // A theme chosen before setup stays chosen.
                                ->afterStateUpdated(fn ($state, callable $set) => $set('preset', $this->chosenTheme() ?? (isset($templates[$state]) ? $templates[$state]->preset() : ThemePresets::DEFAULT)))
                                ->required()
                                ->in([...array_keys($templates), 'blank']),
                            Select::make('preset')
                                ->label('Theme')
                                ->helperText('Colours and fonts. Fine-tune them any time in Publish › Design.')
                                ->options(ThemePresets::names())
                                ->required()
                                ->in(array_keys(ThemePresets::names())),
                            Radio::make('homepage')
                                ->label('Homepage')
                                ->options(['template' => 'The template’s home page', 'starter' => 'Keep the starter homepage'])
                                ->visible(fn (Get $get) => $get('template') !== 'blank')
                                ->required(fn (Get $get) => $get('template') !== 'blank'),
                            Text::make('Everything a template adds is normal content: edit or delete any of it afterwards.'),
                        ]),
                ])
                    ->submitAction(new HtmlString(Blade::render('<x-filament::button type="submit" icon="heroicon-m-check" wire:target="finish">Finish setup</x-filament::button>'))),
            ]);
    }

    public function finish(): void
    {
        abort_unless(self::canAccess(), 403);

        $data = $this->form->getState();
        $user = $this->user();
        $templates = app(StarterTemplates::class);
        // The chosen theme with any changes already made to it, before a template replaces the design.
        $keepsTheme = $data['preset'] === $this->chosenTheme();
        $theme = $keepsTheme
            ? app(SiteDesignService::class)->draft()['theme']
            : ['preset' => $data['preset'], ...ThemePresets::get($data['preset'])];

        DB::transaction(function () use ($data, $user, $templates, $theme, $keepsTheme): void {
            $logo = $data['logo'] ?? null;

            app(UpdateSettings::class)->handle(['site' => array_filter([
                'name' => $data['site_name'],
                'description' => $data['description'],
                'language' => $data['language'],
                'timezone' => $data['timezone'],
                'logo' => is_string($logo) && $logo !== '' ? 'storage/'.$logo : null,
            ], fn ($value) => $value !== null)]);

            $user->forceFill(array_filter([
                'name' => $data['name'],
                'email' => $data['email'],
                'password' => filled($data['password'] ?? null) ? $data['password'] : null,
            ]))->save();

            $template = $templates->get($data['template']);
            $starter = app(StarterHomepage::class);

            // The template's home page takes over from the starter one, unless it was asked to stay.
            if ($template !== null && $data['homepage'] === 'template') {
                $starter->removeIfUntouched($user);
            } else {
                $starter->installIfNew($user);
            }

            if ($template !== null) {
                app(TemplateInstaller::class)->install($user, $template, [
                    'conflicts' => TemplateInstaller::RENAME,
                    'design' => true,
                    'homepage' => $data['homepage'] === 'template',
                    'publish' => true,
                ]);
            }

            if ($template === null || $keepsTheme || $data['preset'] !== $template->preset()) {
                $this->applyTheme($user, $theme);
            }

            $removed = StarterAccounts::removeUnusedMembers($user);

            Setting::query()->updateOrCreate(['key' => self::SETTING], ['value' => 'true', 'type' => 'boolean', 'group' => 'siteSettings']);
            app(AuditLogger::class)->record('site.setup_completed', $user, null, ['template' => $data['template'], 'preset' => $data['preset'], 'demo_members_removed' => $removed]);
        });

        Notification::make()->success()->title('Your website is ready')->body('Edit anything under Write and Publish, or visit the site to see it.')->send();

        $this->redirect(Dashboard::getUrl());
    }

    public function skipAction(): Action
    {
        return Action::make('skip')
            ->label('Skip setup')
            ->link()
            ->color('gray')
            ->requiresConfirmation()
            ->modalHeading('Skip setup?')
            ->modalDescription('You can change everything later in Site Settings and Publish › Design. The demo member sign-ins are removed. This page will not open again.')
            ->action(function (): void {
                abort_unless(self::canAccess(), 403);
                // The demo members' password is public, so they go even when setup is skipped.
                StarterAccounts::removeUnusedMembers($this->user());
                Setting::query()->updateOrCreate(['key' => self::SETTING], ['value' => 'true', 'type' => 'boolean', 'group' => 'siteSettings']);
                $this->redirect(Dashboard::getUrl());
            });
    }

    /**
     * The theme the website was given before setup, or null if it still has
     * the default one.
     */
    private function chosenTheme(): ?string
    {
        $preset = (string) (app(SiteDesignService::class)->draft()['theme']['preset'] ?? '');

        return $preset !== ThemePresets::DEFAULT && array_key_exists($preset, ThemePresets::names()) ? $preset : null;
    }

    /**
     * @param  array<string, mixed>  $theme
     */
    private function applyTheme(User $user, array $theme): void
    {
        $designs = app(SiteDesignService::class);
        $draft = [...$designs->draft(), 'theme' => $theme];

        $designs->saveDraft($user, $draft, $designs->state()->lock_version, 'edited');
        $designs->publish($user, $designs->state()->lock_version);
    }

    private function user(): User
    {
        $user = Auth::user();
        abort_unless($user instanceof User, 403);

        return $user;
    }
}
