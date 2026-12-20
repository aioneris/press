<?php

namespace App\Http\Controllers\Website;

use App\Enums\ContentVisibility;
use App\Http\Controllers\Controller;
use App\Http\Middleware\EnsureUserIsVerified;
use App\Models\AppNotification;
use App\Models\AppRole;
use App\Models\Page;
use App\Models\Setting;
use App\Models\User;
use App\Services\Apps\AccessRules;
use App\Services\Apps\AppRoles;
use App\Services\Billing\PlanNotEnded;
use App\Services\Billing\SubscriptionService;
use App\Services\Website\BlockPresenter;
use App\Services\Website\ContentAccess;
use App\Services\Website\Homepage;
use App\Services\Website\Seo;
use App\Support\Features;
use App\Support\ImpersonationSession;
use App\Support\QrCodeSvg;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

/**
 * A member's account on the website: the pages they can open, their roles,
 * and how they sign in.
 */
class AccountController extends Controller
{
    use RendersContent;

    /** Messages shown in the account. */
    private const MESSAGES = 30;

    public function show(Request $request, Seo $seo, AppRoles $roles): Response
    {
        if (! Features::apps()) {
            // The address is an ordinary page's until apps are switched on.
            return app(PageController::class)->show($request, 'account');
        }

        if ($request->user() === null) {
            return redirect()->guest(route('login'));
        }

        $response = app(EnsureUserIsVerified::class)->handle($request, fn (Request $request) => $this->account($request, $seo, $roles));

        return $this->private($request, $response instanceof Response ? $response : $response->toResponse($request));
    }

    public function join(Request $request, AppRoles $roles, AppRole $role): RedirectResponse
    {
        $roles->join($this->member($request), $role);

        return back()->with('app_notice', ['block' => null, 'message' => __('You now have the role “:role”.', ['role' => $role->name])]);
    }

    public function leave(Request $request, AppRoles $roles, AppRole $role): RedirectResponse
    {
        $roles->leave($this->member($request), $role);

        return back()->with('app_notice', ['block' => null, 'message' => __('You no longer have the role “:role”.', ['role' => $role->name])]);
    }

    /**
     * Open what a message is about, which is also reading it.
     */
    public function openMessage(Request $request, int $message): RedirectResponse
    {
        $found = AppNotification::query()->where('user_id', $this->member($request)->getKey())->findOrFail($message);
        $found->read_at ?? $found->forceFill(['read_at' => now()])->save();

        return redirect()->to($found->url ?? route('website.account'));
    }

    public function readMessages(Request $request): RedirectResponse
    {
        AppNotification::query()->where('user_id', $this->member($request)->getKey())->whereNull('read_at')->update(['read_at' => now()]);

        return back();
    }

    public function destroy(Request $request, SubscriptionService $plans): RedirectResponse
    {
        $user = $this->member($request);

        // Staff accounts are closed in the admin, where what hangs on them is known.
        abort_if(! $user->isStandardUser(), 403);

        if (Features::passwordSignIn()) {
            $request->validate(['confirm' => ['required', 'string', 'current_password']], ['confirm.current_password' => __('That is not your password.')]);
        } elseif (strcasecmp(trim($request->string('confirm')->value()), (string) $user->email) !== 0) {
            throw ValidationException::withMessages(['confirm' => __('Enter the email address of your account.')]);
        }

        // Before signing out, so that they can read why it did not work.
        try {
            $plans->endAllFor($user);
        } catch (PlanNotEnded $e) {
            throw ValidationException::withMessages(['confirm' => $e->getMessage()]);
        }

        Auth::guard('web')->logout();
        $user->delete();
        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return redirect('/');
    }

    private function account(Request $request, Seo $seo, AppRoles $roles): Response
    {
        $user = $request->user();
        abort_if(AccessRules::member($user) === null, 403);

        BlockPresenter::personal($request);
        $title = __('Your account');
        $seo->restricted($title);
        $impersonating = ImpersonationSession::isImpersonating();

        return Inertia::render('website/account', [
            'document_title' => $seo->title(),
            'member' => ['name' => $user->name, 'email' => $user->email],
            'messages' => $this->messages($user),
            'pages' => $this->pages($user),
            'roles' => $user->appRoles()->orderBy('name')->get()->map($this->role(...))->values()->all(),
            'joinable' => $roles->joinable($user)->map($this->role(...))->values()->all(),
            'security' => $impersonating ? null : $this->security($user),
            'can_delete' => ! $impersonating && $user->isStandardUser(),
            'delete_with' => Features::passwordSignIn() ? 'password' : 'email',
        ])->withViewData(['seo' => $seo->toArray()])->toResponse($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function security(User $user): array
    {
        $available = Setting::getBooleanValue('features.enable_two_factor_auth', false);
        $state = match (true) {
            $user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null => 'on',
            $user->two_factor_secret !== null => 'setting_up',
            default => 'off',
        };

        return [
            'password' => Features::passwordSignIn(),
            'must_change_password' => (bool) $user->must_change_password,
            'two_factor' => ! $available ? null : [
                'state' => $state,
                'qr_code' => $state === 'setting_up' ? QrCodeSvg::sanitize($user->twoFactorQrCodeSvg()) : null,
                // Shown while setting it up, and once after new ones were made.
                'recovery_codes' => $state === 'setting_up' || session('status') === 'recovery-codes-generated' ? array_values($user->recoveryCodes()) : [],
            ],
        ];
    }

    /**
     * What automations told them, newest first.
     *
     * @return list<array{id: int, text: string, has_link: bool, unread: bool, date: string|null, when: string|null}>
     */
    private function messages(User $user): array
    {
        return AppNotification::query()->where('user_id', $user->getKey())->latest('id')->limit(self::MESSAGES)->get()
            ->map(fn (AppNotification $message) => [
                'id' => $message->getKey(), 'text' => $message->text, 'has_link' => $message->url !== null, 'unread' => $message->read_at === null,
                'date' => $message->created_at?->toIso8601String(), 'when' => $message->created_at?->locale(app()->getLocale())->diffForHumans(),
            ])->values()->all();
    }

    /**
     * Live app screens this member may open.
     *
     * @return list<array{title: string, url: string, description: string|null}>
     */
    private function pages(User $user): array
    {
        $access = app(ContentAccess::class);
        $homepage = app(Homepage::class);

        return Page::query()->live()->with('publishedVersion')->where('published_visibility', ContentVisibility::SignedIn->value)->limit(100)->get()
            ->filter(fn (Page $page) => $page->publishedVersion !== null && $access->isFor($user, $page->publishedVersion) && ! $homepage->isHomepage($page))
            ->map(fn (Page $page) => [
                'title' => (string) $page->publishedVersion?->get('title'),
                'url' => '/'.$page->published_slug,
                'description' => data_get($page->publishedVersion?->get('seo', []), 'description'),
            ])->sortBy('title', SORT_NATURAL | SORT_FLAG_CASE)->values()->all();
    }

    /**
     * @return array{id: int, name: string, description: string|null, joinable: bool}
     */
    private function role(AppRole $role): array
    {
        return ['id' => $role->getKey(), 'name' => $role->name, 'description' => $role->description, 'joinable' => $role->joinable];
    }

    /**
     * The member changing their own account. Not staff signed in as them.
     */
    private function member(Request $request): User
    {
        $user = $request->user();
        abort_if(! $user instanceof User || ImpersonationSession::isImpersonating() || AccessRules::member($user) === null, 403);

        return $user;
    }
}
