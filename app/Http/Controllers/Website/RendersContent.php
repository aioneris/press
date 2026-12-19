<?php

namespace App\Http\Controllers\Website;

use App\Enums\ContentVisibility;
use App\Http\Middleware\EnsureUserIsVerified;
use App\Models\AppRole;
use App\Models\ContentVersion;
use App\Models\SubscriptionPlan;
use App\Models\VersionedModel;
use App\Services\Apps\AppRoles;
use App\Services\Website\BlockPresenter;
use App\Services\Website\ContentAccess;
use App\Services\Website\Seo;
use App\Support\Features;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;
use Inertia\Response as InertiaResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Shared visibility handling for pages and posts.
 */
trait RendersContent
{
    /**
     * The password form or a 403 when the visitor may not see the content,
     * otherwise null.
     */
    protected function guard(Request $request, VersionedModel $content, ContentVersion $version): ?Response
    {
        $access = app(ContentAccess::class);

        if ($version->get('visibility') === ContentVisibility::SignedIn->value) {
            BlockPresenter::personal($request);
        }

        return match ($access->decide($request, $content, $version)) {
            ContentAccess::ALLOWED => null,
            ContentAccess::FORBIDDEN => abort(403),
            ContentAccess::PASSWORD_REQUIRED => $this->passwordForm($request, $content),
            ContentAccess::SUBSCRIPTION_REQUIRED => $this->subscriptionGate($request, $content, $version),
            ContentAccess::SIGN_IN_REQUIRED => $this->signInGate($request),
            ContentAccess::ROLE_REQUIRED => $this->roleGate($request, $version),
        };
    }

    /**
     * A screen of the app: guests sign in and come back, and an account
     * that still has to be confirmed is asked for that first.
     */
    private function signInGate(Request $request): Response
    {
        $user = $request->user();

        if ($user === null) {
            return redirect()->guest(route('login'));
        }

        // Signed in, but not a member yet: not confirmed, or waiting for approval.
        $response = app(EnsureUserIsVerified::class)->handle($request, fn () => abort(403));

        return $this->private($request, $response instanceof InertiaResponse ? $response->toResponse($request) : $response);
    }

    /**
     * Somebody who can take the role themselves is shown where; for
     * everyone else the screen is closed.
     */
    private function roleGate(Request $request, ContentVersion $version): Response
    {
        $roles = ContentAccess::appRoles($version);
        $role = app(AppRoles::class)->joinable($request->user())->first(fn (AppRole $role) => in_array($role->key, $roles, true));

        abort_if($role === null, 403);

        return redirect()->route('website.account')->with('app_notice', [
            'block' => null, 'message' => __('That page is for members with the role “:role”. You can add it below.', ['role' => $role->name]),
        ]);
    }

    /**
     * What visitors without the right plan see: the title, the excerpt or
     * search description, and the plans that open it. Never the content.
     */
    private function subscriptionGate(Request $request, VersionedModel $content, ContentVersion $version): Response
    {
        $title = (string) $version->get('title');
        $seo = app(Seo::class)->restricted($title);
        $planIds = app(ContentAccess::class)->planIds($content);
        $user = $request->user();

        $plans = SubscriptionPlan::query()->active()->ordered()
            ->when($planIds !== [], fn ($q) => $q->whereIn('id', $planIds))
            ->get(['id', 'name', 'description'])
            ->map(fn (SubscriptionPlan $plan) => ['id' => $plan->id, 'name' => $plan->name, 'description' => $plan->description])
            ->all();

        return $this->private($request, Inertia::render('website/locked', [
            'title' => $title,
            'summary' => $version->get('excerpt') ?: data_get($version->get('seo', []), 'description'),
            'plans' => $plans,
            'any_plan' => $planIds === [],
            'signed_in' => $user !== null,
            'login_url' => Route::has('login') ? route('login') : null,
            'pricing_url' => Features::billing() && Route::has('pricing.show') ? route('pricing.show') : null,
            'document_title' => $seo->title(),
        ])->withViewData(['seo' => $seo->toArray()])->toResponse($request));
    }

    private function passwordForm(Request $request, VersionedModel $content): Response
    {
        $seo = app(Seo::class)->restricted(__('Password required'));

        return $this->private($request, Inertia::render('website/password', [
            'action' => route('website.unlock', ['type' => $content::contentType(), 'id' => $content->getKey()]),
            'document_title' => $seo->title(),
        ])->withViewData(['seo' => $seo->toArray()])->toResponse($request));
    }

    /**
     * Keep a response out of shared caches and search engines.
     */
    protected function private(Request $request, Response $response): Response
    {
        $response->headers->set('Cache-Control', 'no-store, private');
        $response->headers->set('X-Robots-Tag', 'noindex, nofollow');

        return $response;
    }

    /**
     * Finish a content response with the right caching for its visibility.
     */
    protected function respond(Request $request, InertiaResponse $page, ContentVersion $version, ?VersionedModel $content = null): Response
    {
        $response = $page->toResponse($request);

        if (app(ContentAccess::class)->isRestricted($version, $content)) {
            return $this->private($request, $response);
        }

        // Blocks that differ from person to person: search engines may index the page, but nothing may keep it.
        if ($request->attributes->get(BlockPresenter::PERSONAL) === true) {
            $response->headers->set('Cache-Control', 'no-store, private');
        }

        return $response;
    }
}
