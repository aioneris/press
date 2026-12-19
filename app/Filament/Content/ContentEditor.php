<?php

namespace App\Filament\Content;

use App\Enums\ContentVisibility;
use App\Models\Entry;
use App\Models\Post;
use App\Models\SubscriptionPlan;
use App\Models\VersionedModel;
use App\Services\Content\ContentDraftService;
use App\Services\Search\SearchIndex;
use App\Services\Website\PublicCache;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * Converts between the admin form and the content services' input, and
 * maps validation errors back to form fields.
 */
final class ContentEditor
{
    private BlockForm $blocks;

    public function __construct()
    {
        $this->blocks = app(BlockForm::class);
    }

    /**
     * @return array<string, mixed>
     */
    public function toForm(VersionedModel $content): array
    {
        $snapshot = $content->draftVersion !== null ? $content->draftVersion->content : [];
        $input = app(ContentDraftService::class)->inputFromSnapshot($snapshot);

        $input['blocks'] = $this->blocks->toForm($input['blocks'] ?? []);
        $input['password'] = null;
        $input['seo'] = array_merge(['title' => null, 'description' => null, 'og_title' => null, 'og_description' => null, 'canonical_url' => null, 'noindex' => false, 'og_image_id' => null], (array) ($input['seo'] ?? []));
        unset($input['password_hash']);
        $input['plan_ids'] = array_map('intval', $content->plans()->pluck('subscription_plans.id')->all());

        if ($content instanceof Post) {
            $input['comments_enabled'] = $content->comments_enabled;
        }

        if ($content instanceof Entry) {
            $input['values'] = app(EntryForm::class)->toForm($content->collection, (array) ($input['values'] ?? []));
        }

        return $input;
    }

    /**
     * @param  class-string<VersionedModel>  $class
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public function toInput(string $class, array $data): array
    {
        $int = fn (mixed $value): ?int => is_numeric($value) ? (int) $value : null;
        $seo = (array) ($data['seo'] ?? []);

        $input = [
            'title' => (string) ($data['title'] ?? ''),
            'slug' => (string) ($data['slug'] ?? ''),
            'blocks' => $this->blocks->fromForm($data['blocks'] ?? []),
            'featured_image_id' => $int($data['featured_image_id'] ?? null),
            'seo' => [
                'title' => $seo['title'] ?? null ?: null,
                'description' => $seo['description'] ?? null ?: null,
                'og_title' => $seo['og_title'] ?? null ?: null,
                'og_description' => $seo['og_description'] ?? null ?: null,
                'canonical_url' => $seo['canonical_url'] ?? null ?: null,
                'noindex' => (bool) ($seo['noindex'] ?? false),
                'og_image_id' => $int($seo['og_image_id'] ?? null),
            ],
            'visibility' => (string) ($data['visibility'] ?? 'public'),
            'password' => filled($data['password'] ?? null) ? (string) $data['password'] : null,
            'css_id' => filled($data['css_id'] ?? null) ? (string) $data['css_id'] : null,
            'css_class' => filled($data['css_class'] ?? null) ? (string) $data['css_class'] : null,
        ];

        if ($class === Entry::class) {
            unset($input['blocks']);

            return $input + [
                'collection_id' => $int($data['collection_id'] ?? null),
                'excerpt' => $data['excerpt'] ?? null ?: null,
                'values' => app(EntryForm::class)->toInput($int($data['collection_id'] ?? null), (array) ($data['values'] ?? [])),
            ];
        }

        if ($class === Post::class) {
            return $input + [
                'excerpt' => $data['excerpt'] ?? null ?: null,
                'author_id' => $int($data['author_id'] ?? null),
                'category_ids' => array_values(array_map('intval', (array) ($data['category_ids'] ?? []))),
                'tag_ids' => array_values(array_map('intval', (array) ($data['tag_ids'] ?? []))),
                'toc_enabled' => (bool) ($data['toc_enabled'] ?? false),
                'featured' => (bool) ($data['featured'] ?? false),
            ];
        }

        return $input + [
            'template' => (string) ($data['template'] ?? 'default'),
            'show_header' => (bool) ($data['show_header'] ?? true),
            'show_footer' => (bool) ($data['show_footer'] ?? true),
            'app_roles' => ($data['visibility'] ?? null) === ContentVisibility::SignedIn->value ? array_values((array) ($data['app_roles'] ?? [])) : [],
        ];
    }

    /**
     * Plans and comments apply without publishing, so once content is live or
     * scheduled they need the permission to publish it.
     */
    public static function canChangeLiveSettings(?VersionedModel $content): bool
    {
        return $content === null
            || (! $content->isLive() && $content->scheduled_version_id === null)
            || (bool) Auth::user()?->can('publish', $content);
    }

    /**
     * Lock content to the chosen plans (content_plan). Plans live outside
     * the versioned draft, so the change applies straight away. Skipped when
     * the field was hidden (password or private content keeps its plans).
     *
     * @param  array<string, mixed>  $data
     */
    public function syncPlans(VersionedModel $content, array $data): void
    {
        if (! array_key_exists('plan_ids', $data)) {
            return;
        }

        $ids = array_values(array_unique(array_map('intval', array_filter((array) $data['plan_ids'], 'is_numeric'))));
        $changes = $content->plans()->sync(SubscriptionPlan::query()->whereIn('id', $ids)->pluck('id')->all());

        // A lock takes live content out of the sitemap, feed and search (and back in).
        if ($changes['attached'] !== [] || $changes['detached'] !== []) {
            app(PublicCache::class)->flush();
            app(SearchIndex::class)->sync($content);
        }
    }

    /**
     * Allow or stop comments on a post. Like plans, this is not part of the
     * versioned draft, so it applies straight away.
     *
     * @param  array<string, mixed>  $data
     */
    public function syncComments(VersionedModel $content, array $data): void
    {
        if ($content instanceof Post && array_key_exists('comments_enabled', $data)) {
            $content->forceFill(['comments_enabled' => (bool) $data['comments_enabled']])->saveQuietly();
        }
    }

    /**
     * Re-throw a content validation error with form field paths.
     */
    public function formException(ValidationException $e): ValidationException
    {
        $errors = [];

        foreach ($this->blocks->mapErrors($e->errors()) as $key => $messages) {
            $errors[str_starts_with($key, 'data.') ? $key : "data.{$key}"] = $messages;
        }

        return ValidationException::withMessages($errors);
    }
}
