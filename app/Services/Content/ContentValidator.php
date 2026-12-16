<?php

namespace App\Services\Content;

use App\Blocks\BlockControls;
use App\Blocks\BlockRegistry;
use App\Enums\ContentVisibility;
use App\Enums\PageTemplate;
use App\Models\Category;
use App\Models\ContentVersion;
use App\Models\Media;
use App\Models\Page;
use App\Models\Post;
use App\Models\Tag;
use App\Models\User;
use App\Models\VersionedModel;
use App\Support\ReservedSlugs;
use App\Support\SafeUrl;
use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Validates page and post content and turns editor input into a complete,
 * normalised snapshot. This is the only place content rules live; the
 * admin panel and any other entry point go through it.
 */
class ContentValidator
{
    public const SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/';

    /** A page may sit under up to four sections, such as docs/getting-started/installation. */
    public const PAGE_SLUG_PATTERN = '/^[a-z0-9]+(?:-[a-z0-9]+)*(?:\/[a-z0-9]+(?:-[a-z0-9]+)*){0,4}$/';

    private const WORDS_PER_MINUTE = 200;

    public function __construct(
        private readonly BlockRegistry $blocks,
        private readonly ReservedSlugs $reservedSlugs,
        private readonly ContentMediaReferences $mediaReferences,
    ) {}

    /**
     * Validate editor input and build the snapshot to store.
     *
     * @param  class-string<VersionedModel>  $class
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $previous  Snapshot whose password hash may be kept.
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    public function validate(string $class, array $input, ?VersionedModel $content, ?array $previous, User $actor): array
    {
        $isPost = $class === Post::class;

        if ($unknown = array_diff(array_keys($input), $this->allowedFields($isPost))) {
            throw ValidationException::withMessages([
                'content' => 'Unknown field ['.implode(', ', $unknown).'].',
            ]);
        }

        $input = array_replace($this->defaults($isPost, $actor), $input);
        $input['css_class'] = BlockControls::normalizeClasses($input['css_class']) ?: null;

        $validated = Validator::make($input, $this->rules($class, $content, $previous, $actor))->validate();

        $snapshot = [
            'title' => $validated['title'],
            'slug' => $validated['slug'],
            'blocks' => $this->blocks->validate($input['blocks']),
            'featured_image_id' => $validated['featured_image_id'] ?? null,
            'seo' => $this->seo($validated['seo'] ?? []),
            'visibility' => $validated['visibility'],
            'password_hash' => $this->passwordHash($validated, $previous),
            'css_id' => $validated['css_id'] ?? null,
            'css_class' => $validated['css_class'] ?? null,
        ];

        if ($isPost) {
            $snapshot += [
                'excerpt' => $validated['excerpt'] ?? null,
                'author_id' => $validated['author_id'],
                'category_ids' => array_values(array_unique($validated['category_ids'] ?? [])),
                'tag_ids' => array_values(array_unique($validated['tag_ids'] ?? [])),
                'toc_enabled' => (bool) $validated['toc_enabled'],
                'featured' => (bool) $validated['featured'],
                'reading_time_minutes' => $this->readingTime($snapshot['blocks']),
            ];
        } else {
            $snapshot += [
                'template' => $validated['template'],
                'show_header' => (bool) $validated['show_header'],
                'show_footer' => (bool) $validated['show_footer'],
            ];
        }

        $this->assertMediaExists($snapshot);

        return $snapshot;
    }

    /**
     * Re-check a stored snapshot immediately before it goes live: the slug
     * must still be free and every referenced record must still exist.
     *
     * @throws ValidationException
     */
    public function validateForPublication(VersionedModel $content, ContentVersion $version): void
    {
        $snapshot = $version->content;
        $errors = [];

        $slug = $snapshot['slug'] ?? null;

        if (! is_string($slug) || ! preg_match(self::slugPattern($content::class), $slug)) {
            $errors['slug'][] = 'The slug is invalid.';
        } elseif ($content instanceof Page && $this->reservedSlugs->isReserved($slug)) {
            $errors['slug'][] = 'This URL is reserved by the application.';
        } elseif ($this->publishedSlugTaken($content::class, $slug, $content)) {
            $errors['slug'][] = 'Another published item already uses this URL.';
        }

        if (! is_array($snapshot['blocks'] ?? null) || $snapshot['blocks'] === []) {
            $errors['blocks'][] = 'Add some content before publishing.';
        }

        try {
            $this->blocks->validate($this->blocks->upgrade($snapshot['blocks'] ?? []));
        } catch (ValidationException $e) {
            $errors = array_merge_recursive($errors, $e->errors());
        }

        if (($snapshot['visibility'] ?? null) === ContentVisibility::Password->value && blank($snapshot['password_hash'] ?? null)) {
            $errors['password'][] = 'Password-protected content needs a password.';
        }

        if ($content instanceof Post) {
            $this->assertRecordsExist($errors, 'category_ids', Category::class, $snapshot['category_ids'] ?? []);
            $this->assertRecordsExist($errors, 'tag_ids', Tag::class, $snapshot['tag_ids'] ?? []);
            $this->assertRecordsExist($errors, 'author_id', User::class, array_filter([$snapshot['author_id'] ?? null]));
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $this->assertMediaExists($snapshot);
    }

    /**
     * @return list<string>
     */
    private function allowedFields(bool $isPost): array
    {
        $common = ['title', 'slug', 'blocks', 'featured_image_id', 'seo', 'visibility', 'password', 'css_id', 'css_class'];

        return $isPost
            ? [...$common, 'excerpt', 'author_id', 'category_ids', 'tag_ids', 'toc_enabled', 'featured']
            : [...$common, 'template', 'show_header', 'show_footer'];
    }

    /**
     * @return array<string, mixed>
     */
    private function defaults(bool $isPost, User $actor): array
    {
        $defaults = [
            'blocks' => [],
            'featured_image_id' => null,
            'seo' => [],
            'visibility' => ContentVisibility::Public->value,
            'password' => null,
            'css_id' => null,
            'css_class' => null,
        ];

        return $isPost
            ? $defaults + ['excerpt' => null, 'author_id' => $actor->getKey(), 'category_ids' => [], 'tag_ids' => [], 'toc_enabled' => false, 'featured' => false]
            : $defaults + ['template' => PageTemplate::Default->value, 'show_header' => true, 'show_footer' => true];
    }

    /**
     * @param  class-string<VersionedModel>  $class
     * @param  array<string, mixed>|null  $previous
     * @return array<string, mixed>
     */
    private function rules(string $class, ?VersionedModel $content, ?array $previous, User $actor): array
    {
        $hasPreviousPassword = ($previous['visibility'] ?? null) === ContentVisibility::Password->value
            && filled($previous['password_hash'] ?? null);

        $rules = [
            'title' => ['required', 'string', 'max:200'],
            'slug' => ['required', 'string', 'max:120', 'regex:'.self::slugPattern($class), $this->slugRule($class, $content)],
            'blocks' => ['present', 'array'],
            'featured_image_id' => ['nullable', 'integer', 'min:1'],
            'seo' => ['array:title,description,og_title,og_description,canonical_url,noindex,og_image_id'],
            'seo.title' => ['nullable', 'string', 'max:120'],
            'seo.description' => ['nullable', 'string', 'max:320'],
            'seo.og_title' => ['nullable', 'string', 'max:120'],
            'seo.og_description' => ['nullable', 'string', 'max:320'],
            'seo.canonical_url' => ['nullable', 'string', $this->absoluteUrlRule()],
            'seo.noindex' => ['nullable', 'boolean'],
            'seo.og_image_id' => ['nullable', 'integer', 'min:1'],
            'visibility' => ['required', Rule::in(ContentVisibility::values())],
            'css_id' => BlockControls::idRules(),
            'css_class' => BlockControls::classRules(),
        ];

        $rules['password'] = $hasPreviousPassword
            ? ['nullable', 'string', 'min:8', 'max:200']
            : ['nullable', 'required_if:visibility,'.ContentVisibility::Password->value, 'string', 'min:8', 'max:200'];

        if ($class === Post::class) {
            $rules += [
                'excerpt' => ['nullable', 'string', 'max:500'],
                'author_id' => ['required', 'integer', Rule::exists('users', 'id'), $this->authorRule($actor)],
                'category_ids' => ['array', 'list', 'max:50'],
                'category_ids.*' => ['integer', 'distinct', Rule::exists('categories', 'id')],
                'tag_ids' => ['array', 'list', 'max:100'],
                'tag_ids.*' => ['integer', 'distinct', Rule::exists('tags', 'id')],
                'toc_enabled' => ['required', 'boolean'],
                'featured' => ['required', 'boolean'],
            ];
        } else {
            $rules += [
                'template' => ['required', Rule::in(PageTemplate::values())],
                'show_header' => ['required', 'boolean'],
                'show_footer' => ['required', 'boolean'],
            ];
        }

        return $rules;
    }

    /**
     * @param  class-string<VersionedModel>  $class
     */
    /**
     * The address pattern for a page or post slug: pages may be nested.
     */
    public static function slugPattern(string $class): string
    {
        return is_a($class, Page::class, true) ? self::PAGE_SLUG_PATTERN : self::SLUG_PATTERN;
    }

    private function slugRule(string $class, ?VersionedModel $content): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($class, $content): void {
            if (! is_string($value)) {
                return;
            }

            if ($class === Page::class && $this->reservedSlugs->isReserved($value)) {
                $fail('This URL is reserved by the application.');

                return;
            }

            $taken = $class::query()
                ->when($content, fn ($query) => $query->whereKeyNot($content->getKey()))
                ->where(fn ($query) => $query->where('draft_slug', $value)->orWhere('published_slug', $value))
                ->exists();

            if ($taken) {
                $fail('Another item already uses this URL.');
            }
        };
    }

    private function authorRule(User $actor): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($actor): void {
            if ((int) $value !== (int) $actor->getKey() && Gate::forUser($actor)->denies('assignAuthor', Post::class)) {
                $fail('You can only publish posts under your own name.');
            }
        };
    }

    private function absoluteUrlRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if (! SafeUrl::isSafe($value, allowRelative: false) || ! str_starts_with(strtolower((string) $value), 'http')) {
                $fail('The canonical URL must be an absolute http(s) URL.');
            }
        };
    }

    /**
     * @param  class-string<VersionedModel>  $class
     */
    private function publishedSlugTaken(string $class, string $slug, VersionedModel $content): bool
    {
        return $class::query()
            ->whereKeyNot($content->getKey())
            ->where('published_slug', $slug)
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $seo
     * @return array<string, mixed>
     */
    private function seo(array $seo): array
    {
        return [
            'title' => $seo['title'] ?? null,
            'description' => $seo['description'] ?? null,
            'og_title' => $seo['og_title'] ?? null,
            'og_description' => $seo['og_description'] ?? null,
            'canonical_url' => $seo['canonical_url'] ?? null,
            'noindex' => (bool) ($seo['noindex'] ?? false),
            'og_image_id' => $seo['og_image_id'] ?? null,
        ];
    }

    /**
     * Only a hash is ever stored. An existing hash is kept when the content
     * stays password-protected and no new password is given.
     *
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>|null  $previous
     */
    private function passwordHash(array $validated, ?array $previous): ?string
    {
        if ($validated['visibility'] !== ContentVisibility::Password->value) {
            return null;
        }

        if (filled($validated['password'] ?? null)) {
            return Hash::make($validated['password']);
        }

        return $previous['password_hash'] ?? null;
    }

    /**
     * @param  list<array<string, mixed>>  $blocks
     */
    private function readingTime(array $blocks): int
    {
        $words = str_word_count(strip_tags($this->blocks->plainText($blocks)));

        return max(1, (int) ceil($words / self::WORDS_PER_MINUTE));
    }

    /**
     * @param  array<string, mixed>  $snapshot
     *
     * @throws ValidationException
     */
    private function assertMediaExists(array $snapshot): void
    {
        $references = $this->mediaReferences->extract($snapshot);

        if ($references === []) {
            return;
        }

        $existing = Media::query()->whereIn('id', array_unique($references))->pluck('id')->all();
        $errors = [];

        foreach ($references as $path => $id) {
            if (! in_array($id, $existing, true)) {
                $errors[$path][] = 'The selected media no longer exists.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * @param  array<string, list<string>>  $errors
     * @param  class-string<Model>  $model
     * @param  array<int, mixed>  $ids
     */
    private function assertRecordsExist(array &$errors, string $field, string $model, array $ids): void
    {
        $ids = array_values(array_unique(array_filter($ids, 'is_int')));

        if ($ids !== [] && $model::query()->whereIn('id', $ids)->count() !== count($ids)) {
            $errors[$field][] = 'Some selected records no longer exist.';
        }
    }
}
