<?php

namespace App\Services\Website;

use App\Enums\ContentVisibility;
use App\Models\ContentVersion;
use App\Models\CustomerSubscription;
use App\Models\User;
use App\Models\VersionedModel;
use App\Services\Apps\AccessRules;
use App\Support\Features;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

/**
 * Enforces page and post visibility on the server.
 *
 * Password access is remembered in the visitor's session for a limited
 * time and is tied to the current password, so changing the password
 * signs everyone out of that page.
 */
class ContentAccess
{
    public const ALLOWED = 'allowed';

    public const PASSWORD_REQUIRED = 'password_required';

    public const FORBIDDEN = 'forbidden';

    public const SUBSCRIPTION_REQUIRED = 'subscription_required';

    public const SIGN_IN_REQUIRED = 'sign_in_required';

    public const ROLE_REQUIRED = 'role_required';

    private const SESSION_KEY = 'content_access';

    public function __construct(private readonly AccessRules $rules) {}

    /**
     * Public and unlisted content locked to plans, and "Subscribers only"
     * content, need a matching subscription. Staff who can edit it get in.
     *
     * @return self::ALLOWED|self::PASSWORD_REQUIRED|self::FORBIDDEN|self::SUBSCRIPTION_REQUIRED|self::SIGN_IN_REQUIRED|self::ROLE_REQUIRED
     */
    public function decide(Request $request, VersionedModel $content, ContentVersion $version): string
    {
        return match ($this->visibility($version)) {
            ContentVisibility::Public, ContentVisibility::Unlisted => $this->planIds($content) === [] ? self::ALLOWED : $this->subscriptionAccess($request, $content),
            ContentVisibility::Members => $this->subscriptionAccess($request, $content),
            ContentVisibility::Password => $this->hasPasswordAccess($request, $content, $version) ? self::ALLOWED : self::PASSWORD_REQUIRED,
            ContentVisibility::SignedIn => $this->appAccess($request->user(), $content, $version),
            ContentVisibility::Private => $request->user()?->can('view', $content) ? self::ALLOWED : self::FORBIDDEN,
        };
    }

    /**
     * Whether somebody may open a screen of the app. With apps switched off
     * only staff who can see the page in the admin panel get in.
     *
     * @return self::ALLOWED|self::FORBIDDEN|self::SIGN_IN_REQUIRED|self::ROLE_REQUIRED
     */
    public function appAccess(?User $user, VersionedModel $content, ContentVersion $version): string
    {
        if ($user?->can('view', $content)) {
            return self::ALLOWED;
        }

        if (! Features::apps()) {
            return self::FORBIDDEN;
        }

        $member = AccessRules::member($user);

        if ($member === null) {
            return self::SIGN_IN_REQUIRED;
        }

        return $this->isFor($member, $version) ? self::ALLOWED : self::ROLE_REQUIRED;
    }

    /**
     * Whether a screen is meant for this member: no roles, or one of theirs.
     */
    public function isFor(User $member, ContentVersion $version): bool
    {
        $roles = self::appRoles($version);

        return AccessRules::member($member) !== null && ($roles === [] || array_intersect($roles, $this->rules->roles($member)) !== []);
    }

    /**
     * Keys of the app roles a screen is for. Empty: anyone signed in.
     *
     * @return list<string>
     */
    public static function appRoles(ContentVersion $version): array
    {
        return array_values(array_filter((array) $version->get('app_roles', []), is_string(...)));
    }

    /**
     * Ids of the plans the content is locked to.
     *
     * @return list<int>
     */
    public function planIds(VersionedModel $content): array
    {
        return array_map('intval', $content->plans()->pluck('subscription_plans.id')->all());
    }

    /**
     * Whether the content needs a subscription to open.
     */
    public function needsSubscription(VersionedModel $content, ContentVersion $version): bool
    {
        return $this->visibility($version) === ContentVisibility::Members
            || (in_array($this->visibility($version), [ContentVisibility::Public, ContentVisibility::Unlisted], true) && $this->planIds($content) !== []);
    }

    /**
     * @return self::ALLOWED|self::SUBSCRIPTION_REQUIRED
     */
    private function subscriptionAccess(Request $request, VersionedModel $content): string
    {
        $user = $request->user();

        if (! $user instanceof User) {
            return self::SUBSCRIPTION_REQUIRED;
        }

        if ($user->can('view', $content)) {
            return self::ALLOWED;
        }

        $plans = $this->planIds($content);

        $subscribed = CustomerSubscription::query()
            ->where('user_id', $user->id)
            ->entitled()
            ->when($plans !== [], fn ($q) => $q->whereIn('plan_id', $plans))
            ->exists();

        return $subscribed ? self::ALLOWED : self::SUBSCRIPTION_REQUIRED;
    }

    public function visibility(ContentVersion $version): ContentVisibility
    {
        return ContentVisibility::tryFrom((string) $version->get('visibility')) ?? ContentVisibility::Private;
    }

    /**
     * Whether the response must stay out of shared caches and search
     * engines because it is not plain public content.
     */
    public function isRestricted(ContentVersion $version, ?VersionedModel $content = null): bool
    {
        return in_array($this->visibility($version), [ContentVisibility::Password, ContentVisibility::Private, ContentVisibility::Members, ContentVisibility::SignedIn], true)
            || ($content !== null && $this->planIds($content) !== []);
    }

    public function attempt(Request $request, VersionedModel $content, ContentVersion $version, string $password): bool
    {
        $hash = $version->get('password_hash');

        if ($this->visibility($version) !== ContentVisibility::Password || ! is_string($hash) || ! Hash::check($password, $hash)) {
            return false;
        }

        $request->session()->put($this->key($content), [
            'fingerprint' => $this->fingerprint($hash),
            'expires_at' => now()->addMinutes($this->ttlMinutes())->getTimestamp(),
        ]);

        return true;
    }

    private function hasPasswordAccess(Request $request, VersionedModel $content, ContentVersion $version): bool
    {
        $hash = $version->get('password_hash');

        if (! is_string($hash) || $hash === '' || ! $request->hasSession()) {
            return false;
        }

        $grant = $request->session()->get($this->key($content));

        if (! is_array($grant) || ($grant['expires_at'] ?? 0) < now()->getTimestamp()) {
            $request->session()->forget($this->key($content));

            return false;
        }

        return hash_equals($this->fingerprint($hash), (string) ($grant['fingerprint'] ?? ''));
    }

    private function key(VersionedModel $content): string
    {
        return self::SESSION_KEY.'.'.$content::contentType().'_'.$content->getKey();
    }

    private function fingerprint(string $hash): string
    {
        return hash_hmac('sha256', $hash, (string) config('app.key'));
    }

    private function ttlMinutes(): int
    {
        return max(1, (int) config('cms.password_access_minutes', 120));
    }
}
