<?php

namespace App\Services\Design;

use App\Models\DesignPreviewToken;
use App\Models\DesignVersion;
use App\Models\SiteDesign;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;

/**
 * Previewing an unpublished website design on the real public pages.
 *
 * - Designers (users who may manage the design) preview the current draft:
 *   the Design page's preview frame starts this, and it follows every save.
 * - Anyone with a shareable link previews the one version the link was made
 *   for, until the link expires or is revoked.
 *
 * The preview lives in the visitor's session, so they can click around the
 * site. Only the design changes: content still comes from what is published.
 * Previewed responses are never cached or indexed (ApplyDesignPreview).
 */
class DesignPreview
{
    public const SESSION = 'design_preview';

    public const ABILITY = 'manage_design';

    /** How long unsaved edits stay in the preview after the Design page last sent them. */
    private const WORKING_COPY_HOURS = 2;

    public function __construct(
        private readonly SiteDesignService $design,
        private readonly AuditLogger $audit,
    ) {}

    public function startDraft(User $user): void
    {
        session()->put(self::SESSION, [
            'mode' => 'draft',
            'user_id' => $user->getKey(),
            'until' => now()->addHours(2)->getTimestamp(),
        ]);
    }

    /**
     * Unsaved edits from the Design page, so the designer's own preview shows
     * them before the draft is saved. Only that designer sees them.
     *
     * @param  array<string, mixed>  $design  A validated design document.
     */
    public function putWorkingCopy(User $user, array $design): void
    {
        Cache::put($this->workingCopyKey($user), $design, now()->addHours(self::WORKING_COPY_HOURS));
    }

    public function forgetWorkingCopy(User $user): void
    {
        Cache::forget($this->workingCopyKey($user));
    }

    /**
     * @return array{token: string, link: DesignPreviewToken}
     */
    public function createLink(User $actor, DesignVersion $version, ?int $hours = null): array
    {
        Gate::forUser($actor)->authorize(self::ABILITY);

        $hours = min(
            max(1, $hours ?? (int) config('cms.preview.default_ttl_hours', 24)),
            (int) config('cms.preview.max_ttl_hours', 336),
        );

        $token = Str::random(48);

        $link = DesignPreviewToken::query()->create([
            'design_version_id' => $version->getKey(),
            'token_hash' => $this->hash($token),
            'created_by' => $actor->getKey(),
            'expires_at' => now()->addHours($hours),
        ]);

        $this->audit->record('design.preview_link_created', $actor, $this->state(), [
            'version' => $version->version_number,
            'expires_at' => $link->expires_at->toIso8601String(),
        ]);

        return ['token' => $token, 'link' => $link];
    }

    public function revoke(User $actor, DesignPreviewToken $link): void
    {
        Gate::forUser($actor)->authorize(self::ABILITY);

        if ($link->revoked_at === null) {
            $link->forceFill(['revoked_at' => now()])->save();
            $this->audit->record('design.preview_link_revoked', $actor, $this->state(), ['link' => $link->getKey()]);
        }
    }

    /**
     * Start previewing through a shareable link. False for an unknown,
     * expired or revoked link.
     */
    public function startLink(string $token): bool
    {
        $link = DesignPreviewToken::query()->active()->where('token_hash', $this->hash($token))->first();

        if ($link === null) {
            return false;
        }

        $link->forceFill(['last_used_at' => now()])->save();

        session()->put(self::SESSION, [
            'mode' => 'link',
            'token_id' => $link->getKey(),
            'until' => $link->expires_at->getTimestamp(),
        ]);

        return true;
    }

    public function stop(): void
    {
        session()->forget(self::SESSION);
    }

    /**
     * The design this request previews, checked again on every request so a
     * revoked link or a removed permission ends the preview straight away.
     *
     * @return array{design: array<string, mixed>, label: string, mode: string, live?: bool}|null
     */
    public function current(Request $request): ?array
    {
        if (! $request->hasSession()) {
            return null;
        }

        $preview = $request->session()->get(self::SESSION);

        if (! is_array($preview)) {
            return null;
        }

        $result = (int) ($preview['until'] ?? 0) > time() ? match ($preview['mode'] ?? null) {
            'draft' => $this->draftFor($request, $preview),
            'link' => $this->linkFor($preview),
            default => null,
        } : null;

        if ($result === null) {
            $request->session()->forget(self::SESSION);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $preview
     * @return array{design: array<string, mixed>, label: string, mode: string, live?: bool}|null
     */
    private function draftFor(Request $request, array $preview): ?array
    {
        $user = $request->user();

        if (! $user instanceof User || $user->getKey() !== ($preview['user_id'] ?? null) || ! $user->can(self::ABILITY)) {
            return null;
        }

        $working = Cache::get($this->workingCopyKey($user));

        return is_array($working)
            ? ['design' => DesignDocument::hydrate($working), 'label' => 'your unsaved design changes', 'mode' => 'draft']
            // Opening the Design page starts this for the whole session. While
            // the draft is what is live, there is nothing to tell them about.
            : ['design' => $draft = $this->design->draft(), 'label' => 'the draft website design', 'mode' => 'draft', 'live' => $draft == $this->design->published()];
    }

    /**
     * @param  array<string, mixed>  $preview
     * @return array{design: array<string, mixed>, label: string, mode: string, live?: bool}|null
     */
    private function linkFor(array $preview): ?array
    {
        $link = DesignPreviewToken::query()->active()->with('designVersion')->find((int) ($preview['token_id'] ?? 0));

        if ($link === null) {
            return null;
        }

        return [
            'design' => DesignDocument::hydrate($link->designVersion->data),
            'label' => 'website design version '.$link->designVersion->version_number,
            'mode' => 'link',
        ];
    }

    private function state(): SiteDesign
    {
        return $this->design->state();
    }

    private function workingCopyKey(User $user): string
    {
        return 'design-preview:working:'.$user->getKey();
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
