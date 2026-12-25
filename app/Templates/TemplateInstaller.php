<?php

namespace App\Templates;

use App\Enums\MediaVisibility;
use App\Filament\Resources\FormResource;
use App\Models\Category;
use App\Models\Form;
use App\Models\Media;
use App\Models\Page;
use App\Models\Post;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\User;
use App\Models\VersionedModel;
use App\Services\Audit\AuditLogger;
use App\Services\Content\ContentDraftService;
use App\Services\Content\ContentPublisher;
use App\Services\Design\SiteDesignService;
use App\Services\Design\ThemePresets;
use App\Services\Forms\FormFields;
use App\Services\Media\MediaUploader;
use App\Services\Website\Homepage;
use App\Services\Website\PublicCache;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Installs a starter template as ordinary, editable content.
 *
 * Nothing that exists is ever overwritten: a page or post whose address is
 * taken is either added under a free address or left out, as the person
 * chose; categories and tags with the same address are reused; the design
 * is replaced only when asked, and the old one stays in Design history.
 * Everything happens in one transaction, and pictures stored before a
 * failure are deleted again.
 */
final class TemplateInstaller
{
    public const RENAME = 'rename';

    public const SKIP = 'skip';

    /** The website type: the template whose design and home page the site uses. */
    public const SITE_TYPE = 'site.template';

    public function __construct(
        private readonly ContentDraftService $drafts,
        private readonly ContentPublisher $publisher,
        private readonly SiteDesignService $design,
        private readonly MediaUploader $uploader,
        private readonly SampleImages $images,
        private readonly Homepage $homepage,
        private readonly AuditLogger $audit,
        private readonly TemplateStyling $styling,
    ) {}

    /**
     * What installing would do, and what it would run into.
     *
     * @return array{template: string, pages: int, posts: int, forms: int, media: int, conflicts: list<array{type: string, title: string, slug: string}>, has_content: bool, homepage_set: bool, design_customised: bool}
     */
    public function plan(StarterTemplate $template): array
    {
        $definition = $template->definition();
        $conflicts = [];

        foreach (['pages' => Page::class, 'posts' => Post::class] as $group => $class) {
            foreach ($definition[$group] ?? [] as $item) {
                if ($this->slugTaken($class, $item['slug'])) {
                    $conflicts[] = ['type' => $group === 'pages' ? 'page' : 'post', 'title' => $item['title'], 'slug' => $item['slug']];
                }
            }
        }

        $state = $this->design->state();

        return [
            'template' => $template->key(),
            'pages' => count($definition['pages'] ?? []),
            'posts' => count($definition['posts'] ?? []),
            'forms' => count($definition['forms'] ?? []),
            'media' => count($definition['media'] ?? []),
            'conflicts' => $conflicts,
            'has_content' => Page::query()->withTrashed()->exists() || Post::query()->withTrashed()->exists(),
            'homepage_set' => $this->homepage->configuredId() !== null,
            'design_customised' => $state->draft_version_id !== null || $state->published_version_id !== null,
        ];
    }

    /**
     * @param  array{conflicts?: string, design?: bool, homepage?: bool, publish?: bool}  $options
     * @return array{pages: int, posts: int, skipped: list<string>, renamed: array<string, string>, homepage: int|null, design: bool}
     */
    public function install(User $actor, StarterTemplate $template, array $options = []): array
    {
        Gate::forUser($actor)->authorize('modify', Setting::class);

        $options = [
            'conflicts' => in_array($options['conflicts'] ?? null, [self::RENAME, self::SKIP], true) ? $options['conflicts'] : self::RENAME,
            'design' => (bool) ($options['design'] ?? true),
            'homepage' => (bool) ($options['homepage'] ?? true),
            'publish' => (bool) ($options['publish'] ?? true),
        ];

        /** @var list<Media> $stored */
        $stored = [];

        try {
            // A plain closure, not fn (): the list of stored files must be shared, not copied.
            $result = DB::transaction(function () use ($actor, $template, $options, &$stored) {
                return $this->run($actor, $template, $options, $stored);
            });
        } catch (Throwable $e) {
            foreach ($stored as $media) {
                Storage::disk($media->disk)->delete($media->filePaths());
            }

            throw $e;
        }

        app(PublicCache::class)->flush();

        return $result;
    }

    /**
     * @param  array{conflicts: string, design: bool, homepage: bool, publish: bool}  $options
     * @param  list<Media>  $stored
     * @return array{pages: int, posts: int, skipped: list<string>, renamed: array<string, string>, homepage: int|null, design: bool}
     */
    private function run(User $actor, StarterTemplate $template, array $options, array &$stored): array
    {
        $definition = $template->definition();
        $refs = ['media' => [], 'form' => [], 'category' => [], 'tag' => [], 'page' => [], 'post' => [], 'menu' => []];
        $result = ['pages' => 0, 'posts' => 0, 'skipped' => [], 'renamed' => [], 'homepage' => null, 'design' => false];

        foreach ($definition['features'] ?? [] as $key => $enabled) {
            if (is_bool($enabled)) {
                Setting::query()->updateOrCreate(['key' => $key], ['value' => $enabled ? 'true' : 'false', 'type' => 'boolean', 'group' => 'features']);
            }
        }

        foreach ($definition['media'] ?? [] as $key => $spec) {
            $file = match (true) {
                isset($spec['source']) => $this->bundledImage($spec['source'], $spec['file']),
                isset($spec['temp_file']) => $this->downloadedImage($spec['temp_file'], $spec['file']),
                default => $this->images->make($spec['file'], $spec['colors'], $spec['shape'] ?? 'waves', $spec['width'] ?? 1200, $spec['height'] ?? 800),
            };

            try {
                // Sample pictures are kept apart from the site's own uploads.
                $media = $this->uploader->upload($actor, $file, MediaVisibility::Public, $spec['alt'] ?? null, $spec['caption'] ?? null, directory: 'demo/'.Str::slug($template->key()));
            } finally {
                @unlink($file->getRealPath());
            }

            $stored[] = $media;
            $refs['media'][$key] = $media->getKey();
        }

        foreach ($definition['forms'] ?? [] as $key => $spec) {
            $form = new Form([
                'name' => $spec['name'],
                'kind' => $spec['kind'],
                'fields' => FormFields::validate(FormResource::template($spec['kind']), $spec['kind']),
                'notify_emails' => [$actor->email],
                'success_message' => $spec['success_message'] ?? null,
            ]);
            $form->forceFill(['created_by' => $actor->getKey()])->save();
            $refs['form'][$key] = $form->getKey();
        }

        foreach (['categories' => Category::class, 'tags' => Tag::class] as $group => $class) {
            foreach ($definition[$group] ?? [] as $key => $name) {
                $refs[$group === 'categories' ? 'category' : 'tag'][$key] = $class::query()
                    ->firstOrCreate(['slug' => Str::slug($name)], ['name' => $name])
                    ->getKey();
            }
        }

        // Settle every address before creating anything, so links between
        // pages point at the address each one really gets.
        $slugs = ['page' => [], 'post' => []];
        $skip = ['page' => [], 'post' => []];

        foreach (['page' => Page::class, 'post' => Post::class] as $type => $class) {
            foreach ($definition[$type === 'page' ? 'pages' : 'posts'] ?? [] as $key => $item) {
                $slug = $item['slug'];

                if ($this->slugTaken($class, $slug)) {
                    if ($options['conflicts'] === self::SKIP) {
                        $skip[$type][$key] = true;
                        $result['skipped'][] = $item['title'];
                        $refs[$type][$key] = $this->existingId($class, $slug);
                    } else {
                        $free = $this->freeSlug($class, $slug);
                        $result['renamed'][$slug] = $free;
                        $slug = $free;
                    }
                }

                $slugs[$type][$key] = $slug;
            }
        }

        // Posts first, so lists of recent posts on the pages have something to show.
        foreach (['post' => Post::class, 'page' => Page::class] as $type => $class) {
            foreach ($definition[$type === 'page' ? 'pages' : 'posts'] ?? [] as $key => $item) {
                if (isset($skip[$type][$key])) {
                    continue;
                }

                $input = $this->resolve([...$item, 'slug' => $slugs[$type][$key]], $refs, $slugs);

                if ($type === 'post') {
                    $input['author_id'] = $actor->getKey();
                }

                /** @var VersionedModel $content */
                $content = $this->drafts->create($actor, $class, $input, 'Created from the '.$template->name().' template');

                if ($options['publish']) {
                    $this->publisher->publish($actor, $content->fresh() ?? $content);
                }

                $refs[$type][$key] = $content->getKey();
                $result[$type === 'page' ? 'pages' : 'posts']++;
            }
        }

        $home = $definition['homepage'] ?? null;

        if ($options['homepage'] && is_string($home) && ! isset($skip['page'][$home]) && isset($refs['page'][$home])) {
            $page = Page::query()->find($refs['page'][$home]);

            if ($this->homepage->isEligible($page)) {
                Setting::query()->updateOrCreate(
                    ['key' => Homepage::SETTING],
                    ['value' => (string) $page->getKey(), 'type' => 'string', 'group' => 'site'],
                );
                $result['homepage'] = $page->getKey();
            }
        }

        // A template installed with its design and home page is what the site now is.
        if ($options['design'] && $result['homepage'] !== null) {
            Setting::query()->updateOrCreate(
                ['key' => self::SITE_TYPE],
                ['value' => $template->key(), 'type' => 'string', 'group' => 'site'],
            );
        }

        if ($options['design'] && isset($definition['design'])) {
            $this->applyDesign($actor, $template, $definition['design'], $refs, $slugs, $options['publish']);
            $result['design'] = true;
        }

        $this->audit->record('template.installed', $actor, null, [
            'template' => $template->key(),
            'pages' => $result['pages'],
            'posts' => $result['posts'],
            'skipped' => count($result['skipped']),
            'design' => $result['design'],
        ]);

        return $result;
    }

    /**
     * A copy of a picture that ships with the app (under resources/), so the
     * upload can move and delete it without touching the original.
     */
    private function bundledImage(string $source, string $filename): UploadedFile
    {
        $original = resource_path($source);

        if (str_contains($source, '..') || ! is_file($original)) {
            throw new RuntimeException("Template picture [{$source}] is missing.");
        }

        $copy = (string) tempnam(sys_get_temp_dir(), 'cp-sample-');
        copy($original, $copy);

        return new UploadedFile($copy, $filename, (string) mime_content_type($original), null, true);
    }

    /**
     * A picture fetched for the template (such as a stock photo), waiting in
     * the temporary directory. The upload moves it and checks its contents.
     */
    private function downloadedImage(string $path, string $filename): UploadedFile
    {
        $real = realpath($path);
        $temp = realpath(sys_get_temp_dir());

        if ($real === false || $temp === false || ! str_starts_with($real, $temp.DIRECTORY_SEPARATOR) || ! is_file($real)) {
            throw new RuntimeException("Template picture [{$filename}] is missing.");
        }

        return new UploadedFile($real, $filename, (string) mime_content_type($real), null, true);
    }

    /**
     * @param  array<string, mixed>  $design
     * @param  array<string, array<string, int|string|null>>  $refs
     * @param  array<string, array<string, string>>  $slugs
     */
    private function applyDesign(User $actor, StarterTemplate $template, array $design, array $refs, array $slugs, bool $publish): void
    {
        $menus = [];

        foreach ($design['menus'] ?? [] as $key => $menu) {
            $refs['menu'][(string) $key] = (string) Str::uuid();
            $menus[] = ['id' => $refs['menu'][(string) $key], 'name' => $menu['name'], 'items' => $menu['items']];
        }

        $current = $this->design->draft();
        $document = $this->resolve([
            ...$design,
            'menus' => $menus,
            // The preset, with any settings the template adjusts (design.theme).
            'theme' => array_replace_recursive(['preset' => $template->preset(), ...ThemePresets::get($template->preset())], $design['theme'] ?? []),
            // Custom CSS the site owner wrote is never replaced (see TemplateStyling).
            'custom_css' => [
                ...$current['custom_css'],
                'website' => $this->styling->forInstall($current['custom_css']['website'] ?? null, $template),
            ],
        ], $refs, $slugs);

        // A link to a page that was left out (or never created) is dropped
        // rather than saved pointing at nothing.
        foreach ($document['menus'] as $m => $menu) {
            $document['menus'][$m]['items'] = array_values(array_filter(
                $menu['items'],
                fn (array $item) => ! in_array($item['type'], ['page', 'post', 'category'], true) || ($item['target'] ?? null) !== null,
            ));
        }

        $this->design->saveDraft($actor, $document, $this->design->state()->lock_version, 'template');

        if ($document['custom_css']['website'] !== $current['custom_css']['website']) {
            $this->styling->remember($document['custom_css']['website']);
        }

        if ($publish) {
            $this->design->publish($actor, $this->design->state()->lock_version);
        }
    }

    /**
     * Swap placeholders for real IDs and addresses.
     *
     * @param  array<string, array<string, int|string|null>>  $refs
     * @param  array<string, array<string, string>>  $slugs
     */
    private function resolve(mixed $value, array $refs, array $slugs): mixed
    {
        if (is_array($value)) {
            return array_map(fn ($item) => $this->resolve($item, $refs, $slugs), $value);
        }

        if (! is_string($value)) {
            return $value;
        }

        if (preg_match('/^@(media|form|page|post|category|tag|menu):([a-z0-9_-]+)$/', $value, $match) === 1) {
            return $refs[$match[1]][$match[2]] ?? null;
        }

        if (str_contains($value, '{site:name}')) {
            $value = str_replace('{site:name}', (string) Setting::getValue('site.name', config('app.name')), $value);
        }

        return preg_replace_callback('/\{(page|post):([a-z0-9_-]+)\}/', function (array $match) use ($slugs): string {
            $slug = $slugs[$match[1]][$match[2]] ?? null;

            if ($slug === null) {
                return '/';
            }

            return $match[1] === 'post' ? "/blog/{$slug}" : "/{$slug}";
        }, $value) ?? $value;
    }

    /**
     * @param  class-string<VersionedModel>  $class
     */
    private function slugTaken(string $class, string $slug): bool
    {
        return $class::query()->withTrashed()
            ->where(fn ($q) => $q->where('draft_slug', $slug)->orWhere('published_slug', $slug))
            ->exists();
    }

    /**
     * @param  class-string<VersionedModel>  $class
     */
    private function existingId(string $class, string $slug): ?int
    {
        $id = $class::query()
            ->where(fn ($q) => $q->where('published_slug', $slug)->orWhere('draft_slug', $slug))
            // Spelled out, as PostgreSQL puts the NULL of a draft-only item first in a descending order.
            ->orderByRaw('CASE WHEN published_slug = ? THEN 0 WHEN published_slug IS NULL THEN 2 ELSE 1 END', [$slug])
            ->value('id');

        return $id === null ? null : (int) $id;
    }

    /**
     * @param  class-string<VersionedModel>  $class
     */
    private function freeSlug(string $class, string $base): string
    {
        $suffix = 2;

        do {
            $slug = mb_substr($base, 0, 110)."-{$suffix}";
            $suffix++;
        } while ($this->slugTaken($class, $slug));

        return $slug;
    }
}
