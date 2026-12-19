<?php

namespace App\Support;

use App\Extensions\Entitlements;
use App\Models\Setting;
use App\Models\User;
use App\Services\Mail\MailDeliveryTest;
use Filament\Facades\Filament;

/**
 * Central source of truth for optional modules.
 *
 * Each module is controlled by a boolean setting in the "features" group, so
 * administrators can switch it on or off from the Site Settings page without
 * a deployment. Modules that depend on external credentials (social login,
 * billing) are additionally unavailable until those credentials exist.
 */
final class Features
{
    public const REGISTRATION = 'features.enable_registration';

    public const SOCIAL_LOGIN = 'features.social_login';

    /** Sign in with a code or link sent by email. */
    public const MAGIC_LINK = 'features.magic_link';

    /** New accounts must confirm their email address (needs a passed mail test). */
    public const EMAIL_VERIFICATION = 'features.enable_email_verification';

    /** Sign in with a password on the website (off: email codes only). */
    public const PASSWORD_LOGIN = 'features.password_login';

    /** New accounts join a waiting list until an administrator approves them. */
    public const REGISTRATION_APPROVAL = 'features.registration_approval';

    /** Message shown at the top of every page while maintenance mode is on. */
    public const MAINTENANCE_MESSAGE = 'features.maintenance_message';

    public const BILLING = 'features.billing';

    public const BLOG = 'features.blog';

    public const NEWSLETTER = 'features.newsletter';

    public const CONTACT_FORMS = 'features.contact_forms';

    /** Comments on blog posts (each post can also turn them off). */
    public const COMMENTS = 'features.comments';

    /** Structured content such as properties or jobs. Off until somebody wants it. */
    public const COLLECTIONS = 'features.collections';

    /** Members sign in and work with collections: roles, forms, records and their own pages. */
    public const APPS = 'features.apps';

    public const PUBLIC_SEARCH = 'features.public_search';

    public const DARK_MODE = 'features.dark_mode';

    public const ANALYTICS = 'features.analytics';

    /** Visitors may sign in to the member area (subscriptions, profile). */
    public const MEMBER_ACCOUNTS = 'features.member_accounts';

    /**
     * Social login providers supported by the application.
     */
    public const SOCIAL_PROVIDERS = ['google', 'github'];

    /**
     * Defaults applied when a feature has no stored setting yet. Modules that
     * existed before this class keep their previous behaviour (enabled).
     *
     * @var array<string, bool>
     */
    private const DEFAULTS = [
        self::REGISTRATION => false,
        self::SOCIAL_LOGIN => true,
        self::MAGIC_LINK => true,
        self::BILLING => true,
        self::BLOG => true,
        self::NEWSLETTER => false,
        self::CONTACT_FORMS => true,
        self::COMMENTS => true,
        self::COLLECTIONS => false,
        self::APPS => false,
        self::PUBLIC_SEARCH => true,
        self::DARK_MODE => true,
        self::ANALYTICS => true,
        self::MEMBER_ACCOUNTS => true,
    ];

    /**
     * Module name => setting key, used by the feature middleware.
     *
     * @var array<string, string>
     */
    private const MODULES = [
        'registration' => self::REGISTRATION,
        'social_login' => self::SOCIAL_LOGIN,
        'magic_link' => self::MAGIC_LINK,
        'billing' => self::BILLING,
        'blog' => self::BLOG,
        'newsletter' => self::NEWSLETTER,
        'contact_forms' => self::CONTACT_FORMS,
        'comments' => self::COMMENTS,
        'collections' => self::COLLECTIONS,
        'apps' => self::APPS,
        'public_search' => self::PUBLIC_SEARCH,
        'dark_mode' => self::DARK_MODE,
        'analytics' => self::ANALYTICS,
        'member_accounts' => self::MEMBER_ACCOUNTS,
    ];

    /**
     * Default value per setting key, used when nothing is stored yet.
     *
     * @return array<string, bool>
     */
    public static function defaults(): array
    {
        return self::DEFAULTS;
    }

    /**
     * Whether the given setting-backed feature is switched on (and, for a
     * module, included in the plan).
     */
    public static function enabled(string $key): bool
    {
        if (! self::entitledSetting($key)) {
            return false;
        }

        // Without member accounts nobody outside the staff can sign up.
        if ($key === self::REGISTRATION && ! self::enabled(self::MEMBER_ACCOUNTS)) {
            return false;
        }

        return Setting::getBooleanValue($key, self::DEFAULTS[$key] ?? false);
    }

    /**
     * Whether the plan includes a feature, by module short name (see
     * modules()) or a package's own feature name. Always true in the
     * open-source edition.
     */
    public static function entitled(string $feature): bool
    {
        return app(Entitlements::class)->allows($feature);
    }

    /**
     * Whether the plan includes the module behind a "features.*" setting key.
     * Settings that are not modules are always included.
     */
    public static function entitledSetting(string $key): bool
    {
        $module = array_search($key, self::MODULES, true);

        return $module === false || self::entitled($module);
    }

    /**
     * Whether visitors may have accounts and use the member area. When off,
     * only staff (users who can open the admin panel) can sign in.
     */
    public static function memberAccounts(): bool
    {
        return self::enabled(self::MEMBER_ACCOUNTS);
    }

    public static function canSignIn(User $user): bool
    {
        return self::memberAccounts() || $user->canAccessPanel(Filament::getPanel('admin'));
    }

    /**
     * Whether a module (by short name, e.g. "billing") is available.
     */
    public static function module(string $module): bool
    {
        return match ($module) {
            'billing' => self::billing(),
            'social_login' => self::socialProviders() !== [],
            'magic_link' => self::emailSignIn(),
            'apps' => self::apps(),
            default => isset(self::MODULES[$module]) && self::enabled(self::MODULES[$module]),
        };
    }

    /**
     * @return list<string>
     */
    public static function modules(): array
    {
        return array_keys(self::MODULES);
    }

    /**
     * Customer-facing billing requires the install-level switch
     * (BILLING_ENABLED, on unless turned off), the administrator toggle and
     * member accounts (subscriptions belong to members).
     */
    public static function billing(): bool
    {
        return (bool) config('billing.enabled') && self::enabled(self::BILLING) && self::memberAccounts();
    }

    /**
     * Members working with the website's collections. Needs the collections
     * themselves and member accounts.
     */
    public static function apps(): bool
    {
        return self::enabled(self::APPS) && self::enabled(self::COLLECTIONS) && self::memberAccounts();
    }

    /**
     * Whether email can actually reach people. Outside production the log
     * mailer is fine (codes show up in the log); in production a real
     * provider is needed, from Site Settings › Email Clients or .env.
     */
    public static function mailConfigured(): bool
    {
        if (! app()->isProduction()) {
            return true;
        }

        return match (config('mail.default')) {
            null, 'log', 'array' => false,
            'resend' => filled(config('services.resend.key')),
            'postmark' => filled(config('services.postmark.token')),
            'cloudflare' => filled(config('services.cloudflare_email.account_id')) && filled(config('services.cloudflare_email.token')),
            'mailgun' => filled(config('services.mailgun.secret')) && filled(config('services.mailgun.domain')),
            default => true,
        };
    }

    /**
     * Whether people must confirm their email address. Off by default, and
     * only takes effect once a test email has arrived with the current mail
     * settings (Site Settings › Email Clients), so broken email never locks
     * anyone out.
     */
    public static function emailVerification(): bool
    {
        return Setting::getBooleanValue(self::EMAIL_VERIFICATION, false)
            && app(MailDeliveryTest::class)->passed();
    }

    /**
     * Sign in (and sign up) with a code or link sent by email: switched on,
     * in the plan, and email can be delivered.
     */
    public static function emailSignIn(): bool
    {
        return self::enabled(self::MAGIC_LINK) && self::mailConfigured();
    }

    /**
     * Whether the website accepts passwords. Off only when email sign-in is
     * set as the only method and actually works, so a missing mail provider
     * never locks everyone out.
     */
    public static function passwordSignIn(): bool
    {
        return Setting::getBooleanValue(self::PASSWORD_LOGIN, true) || ! self::emailSignIn();
    }

    /**
     * Whether new sign-ups wait for approval instead of getting in at once.
     */
    public static function registrationNeedsApproval(): bool
    {
        return Setting::getBooleanValue(self::REGISTRATION_APPROVAL, false);
    }

    /**
     * Why this user may not sign in to the website, or null when they may.
     */
    public static function signInBlockedReason(User $user): ?string
    {
        if ($user->isWaitlisted()) {
            return __('Thanks for signing up! Your account is on the waiting list. We will email you as soon as it is approved.');
        }

        return self::canSignIn($user) ? null : __('Member sign-in is not available on this site.');
    }

    /**
     * The maintenance notice, or null when maintenance mode is off.
     */
    public static function maintenanceMessage(): ?string
    {
        if (! Setting::getBooleanValue('features.maintenance_mode', false)) {
            return null;
        }

        return filled($message = Setting::getValue(self::MAINTENANCE_MESSAGE))
            ? (string) $message
            : __('We are doing some maintenance. The site will be back shortly.');
    }

    /**
     * Providers that are switched on and have credentials stored.
     *
     * @return list<string>
     */
    public static function socialProviders(): array
    {
        if (! self::enabled(self::SOCIAL_LOGIN)) {
            return [];
        }

        return array_values(array_filter(
            self::SOCIAL_PROVIDERS,
            fn (string $provider): bool => self::socialProviderConfigured($provider),
        ));
    }

    public static function socialProviderAvailable(string $provider): bool
    {
        return in_array($provider, self::socialProviders(), true);
    }

    private static function socialProviderConfigured(string $provider): bool
    {
        return filled(Setting::getValue("social.{$provider}.client_id"))
            && filled(Setting::getValue("social.{$provider}.client_secret"));
    }

    /**
     * Feature flags that are safe to expose to the browser.
     *
     * @return array<string, bool|list<string>>
     */
    public static function forFrontend(): array
    {
        return [
            'registration' => self::enabled(self::REGISTRATION),
            'magic_link' => self::emailSignIn(),
            'password_login' => self::passwordSignIn(),
            'registration_approval' => self::enabled(self::REGISTRATION) && self::registrationNeedsApproval(),
            'social_providers' => self::socialProviders(),
            'billing' => self::billing(),
            'blog' => self::enabled(self::BLOG),
            'newsletter' => self::enabled(self::NEWSLETTER),
            'contact_forms' => self::enabled(self::CONTACT_FORMS),
            'comments' => self::enabled(self::BLOG) && self::enabled(self::COMMENTS),
            'public_search' => self::enabled(self::PUBLIC_SEARCH),
            'dark_mode' => self::enabled(self::DARK_MODE),
            'member_accounts' => self::memberAccounts(),
        ];
    }
}
