<?php

namespace App\Services\Portability;

use App\Enums\CommentStatus;
use App\Enums\ContentVisibility;
use App\Enums\EntryFieldType;
use App\Models\AppRole;
use App\Models\Automation;
use App\Models\Category;
use App\Models\Comment;
use App\Models\ContentCollection;
use App\Models\ContentVersion;
use App\Models\Entry;
use App\Models\Form;
use App\Models\Media;
use App\Models\Page;
use App\Models\Post;
use App\Models\ReusableSection;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\ThemePreset;
use App\Models\User;
use App\Models\VersionedModel;
use App\Services\Apps\AppBlocks;
use App\Services\Apps\AppSettings;
use App\Services\Audit\AuditLogger;
use App\Services\Content\ContentDraftService;
use App\Services\Design\SiteDesignService;
use App\Services\Updates\UpdateManager;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use RuntimeException;
use ZipArchive;

/**
 * Writes the website's content to an export archive (see ExportFormat).
 *
 * @phpstan-type Selection array{pages?: list<int>, posts?: list<int>, collections?: list<int>, design?: bool, settings?: bool, pricing?: bool}
 */
final class SiteExporter
{
    public function __construct(
        private readonly ContentDraftService $drafts,
        private readonly SiteDesignService $design,
        private readonly AuditLogger $audit,
        private readonly PlanTransfer $plans,
    ) {}

    /**
     * Build the archive and return its path. The caller sends or moves it,
     * then deletes it.
     *
     * @param  Selection|null  $only  What to export, with just what it uses; the whole website when null.
     */
    public function export(User $actor, bool $withMedia = true, ?array $only = null): string
    {
        Gate::forUser($actor)->authorize('modify', Setting::class);

        if (($only['pricing'] ?? false) && ! PlanTransfer::allowed($actor)) {
            throw new AuthorizationException('You may not export subscription plans.');
        }

        $content = $only === null ? $this->content($withMedia) : $this->selection($only, $withMedia);
        $path = $this->archive($content, $withMedia, Setting::getValue('site.name'));

        $this->audit->record('site.exported', $actor, null, ['media_files' => $withMedia] + ($only === null ? [] : ['pages' => count($content['pages']), 'posts' => count($content['posts']), 'entries' => count($content['entries']), 'design' => $only['design'] ?? false, 'settings' => $only['settings'] ?? false, 'pricing' => $only['pricing'] ?? false]));

        return $path;
    }

    /**
     * An archive of pages that are not in the database, such as the ones a
     * template ships. Needs no database.
     *
     * @param  list<array<string, mixed>>  $pages  editor input, without media or other references
     */
    public function pagesArchive(array $pages): string
    {
        return $this->archive([
            ...$this->nothing(),
            'pages' => array_map(fn (array $page, int $i) => ['id' => $i + 1, 'archived' => false, 'published' => $page, 'draft' => null], $pages, array_keys($pages)),
        ], false, null);
    }

    /**
     * @param  array<string, mixed>  $content
     */
    private function archive(array $content, bool $withMedia, ?string $siteName): string
    {
        $path = tempnam(sys_get_temp_dir(), 'cp-export-');
        $zip = new ZipArchive;

        if ($zip->open($path, ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('The export archive could not be created.');
        }

        $zip->addFromString(ExportFormat::MANIFEST, $this->json([
            'format' => ExportFormat::FORMAT,
            'version' => match (true) {
                isset($content['pricing']) => ExportFormat::VERSION_WITH_PRICING,
                $this->usesApps($content) => ExportFormat::VERSION_WITH_APPS,
                $content['collections'] !== [] => ExportFormat::VERSION_WITH_COLLECTIONS,
                default => ExportFormat::VERSION,
            },
            'exported_at' => now()->toIso8601String(),
            'application' => 'Press by C',
            'application_version' => app(UpdateManager::class)->currentVersion(),
            'site_name' => $siteName,
            'media_files' => $withMedia,
            'counts' => array_map('count', array_filter($content, fn ($value) => is_array($value) && array_is_list($value))),
        ]));
        $zip->addFromString(ExportFormat::CONTENT, $this->json($content));

        if ($withMedia) {
            foreach (Media::query()->whereIn('id', array_column($content['media'], 'id'))->orderBy('id')->cursor() as $media) {
                $disk = Storage::disk($media->disk);

                if ($disk->exists($media->path)) {
                    $zip->addFromString("media/{$media->id}.{$media->extension}", (string) $disk->get($media->path));
                }
            }
        }

        $zip->close();

        return $path;
    }

    /**
     * @return array<string, mixed>
     */
    public function content(bool $withMedia = true): array
    {
        return [
            'settings' => $this->settings(),
            'categories' => $this->terms(Category::class),
            'tags' => $this->terms(Tag::class),
            'media' => $this->media($withMedia),
            'forms' => $this->forms(),
            'sections' => $this->sections(),
            'posts' => $this->items(Post::class),
            'comments' => $this->comments(),
            'pages' => $this->items(Page::class),
            'app_roles' => $this->roles(),
            'collections' => $this->collections(),
            'entries' => $this->entries(),
            'automations' => $this->automations(),
            'theme_presets' => ThemePreset::query()->orderBy('id')->get()->map(fn (ThemePreset $p) => $p->only(['name', 'theme']))->all(),
            'design' => $this->design(),
        ];
    }

    /**
     * Only the chosen pages and posts, with the pictures, forms, reusable
     * sections, categories and tags they use, and the design and settings
     * when asked. No comments: the file is for updating another website.
     *
     * @param  Selection  $only
     * @return array<string, mixed>
     */
    public function selection(array $only, bool $withMedia = true): array
    {
        $pages = $this->items(Page::class, $only['pages'] ?? []);
        $posts = $this->items(Post::class, $only['posts'] ?? []);
        $chosen = $only['collections'] ?? [];
        $entries = $chosen === [] ? [] : $this->entries($chosen);
        $collections = $this->collections($chosen);
        $sections = [];
        $used = [];
        $this->collectReferences([$pages, $posts, $collections, $entries], $used);

        // Sections hold each other and list collections, which link to other collections and may
        // have a section as layout: follow them until nothing new turns up.
        do {
            $automations = $this->automations(array_column($collections, 'key'));
            $added = $this->collections([], array_diff($this->namedCollections([$pages, $posts, $sections, $collections, $automations]), array_column($collections, 'key')));
            array_push($collections, ...$added);
            $this->collectReferences($added, $used);

            $found = $this->sections(array_diff(array_keys($used['section'] ?? []), array_column($sections, 'id')));
            array_push($sections, ...$found);
            $this->collectReferences($found, $used);
        } while ($added !== [] || $found !== []);

        $design = ($only['design'] ?? false) ? $this->design() : ['published' => null, 'draft' => null];
        $settings = ($only['settings'] ?? false) ? $this->settings() : [];
        $linked = ['page' => [], 'post' => array_keys($used['post'] ?? []), 'category' => []];

        foreach ($design as $document) {
            foreach ($document['menus'] ?? [] as $menu) {
                $this->collectTargets($menu['items'], $linked);
            }
        }

        foreach (ExportFormat::PAGE_SETTINGS as $key) {
            $linked['page'][] = (int) ($settings[$key]['value'] ?? 0);
        }

        return [
            ...$this->nothing(),
            'categories' => $this->terms(Category::class, array_keys($used['category'] ?? [])),
            'tags' => $this->terms(Tag::class, array_keys($used['tag'] ?? [])),
            'media' => $this->media($withMedia, array_keys($used['media'] ?? [])),
            'forms' => $this->forms(array_keys($used['form'] ?? [])),
            'sections' => $sections,
            'posts' => $posts,
            'pages' => $pages,
            'app_roles' => $this->roles($this->namedRoles([$pages, $sections, $collections])),
            'collections' => $collections,
            'entries' => $entries,
            'automations' => $automations,
            'design' => $design,
            'settings' => $settings,
            ...(($only['pricing'] ?? false) ? ['pricing' => $this->plans->export()] : []),
            // What lists, menus and settings point at that is not in the file: found by address on the other website.
            'linked' => [
                'page' => $this->addresses(Page::class, array_diff($linked['page'], array_column($pages, 'id'))),
                'post' => $this->addresses(Post::class, array_diff($linked['post'], array_column($posts, 'id'))),
                'category' => Category::query()->whereIn('id', array_diff($linked['category'], array_keys($used['category'] ?? [])))->orderBy('id')->get(['id', 'slug'])
                    ->map(fn (Category $category) => $category->only(['id', 'slug']))->values()->all(),
                'entry' => $this->entryAddresses(array_diff(array_keys($used['entry'] ?? []), array_column($entries, 'id'))),
            ],
        ];
    }

    /**
     * @param  list<array<string, mixed>>  $items  menu items
     * @param  array{page: list<int>, post: list<int>, category: list<int>}  $linked
     */
    private function collectTargets(array $items, array &$linked): void
    {
        foreach ($items as $item) {
            $kind = $item['type'] === 'anchor' ? 'page' : $item['type'];

            if (isset($linked[$kind]) && is_int($item['target'] ?? null)) {
                $linked[$kind][] = $item['target'];
            }

            $this->collectTargets($item['children'] ?? [], $linked);
        }
    }

    /**
     * @param  class-string<VersionedModel>  $class
     * @param  array<int>  $ids
     * @return list<array{id: int, slug: string}>
     */
    private function addresses(string $class, array $ids): array
    {
        return $class::query()->whereIn('id', $ids)->orderBy('id')->get(['id', 'published_slug', 'draft_slug'])
            ->map(fn (VersionedModel $item) => ['id' => $item->getKey(), 'slug' => (string) ($item->published_slug ?? $item->draft_slug)])
            ->filter(fn (array $item) => $item['slug'] !== '')
            ->values()->all();
    }

    /**
     * @param  array<int>  $ids
     * @return list<array{id: int, collection: string, slug: string}>
     */
    private function entryAddresses(array $ids): array
    {
        return Entry::query()->whereIn('id', $ids)->with('collection')->orderBy('id')->get()
            ->map(fn (Entry $entry) => ['id' => $entry->getKey(), 'collection' => $entry->collection->key, 'slug' => (string) ($entry->published_slug ?? $entry->draft_slug)])
            ->filter(fn (array $item) => $item['slug'] !== '')
            ->values()->all();
    }

    /**
     * @return array{published: array<string, mixed>|null, draft: array<string, mixed>|null}
     */
    private function design(): array
    {
        return [
            'published' => $this->design->state()->publishedVersion?->data,
            'draft' => $this->design->state()->draftVersion?->data,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function nothing(): array
    {
        return [
            'settings' => [], 'categories' => [], 'tags' => [], 'media' => [], 'forms' => [], 'sections' => [],
            'posts' => [], 'comments' => [], 'pages' => [], 'app_roles' => [], 'collections' => [], 'entries' => [], 'automations' => [], 'theme_presets' => [], 'design' => ['published' => null, 'draft' => null],
        ];
    }

    /**
     * Every ID the content points at, by kind (ExportFormat::REFERENCE_KEYS).
     *
     * @param  array<array-key, mixed>  $data
     * @param  array<string, array<int, true>>  $used
     */
    private function collectReferences(array $data, array &$used): void
    {
        foreach ($data as $key => $value) {
            $kind = is_string($key) ? (ExportFormat::REFERENCE_KEYS[$key] ?? null) : null;

            if ($kind !== null) {
                foreach ((array) $value as $id) {
                    if (is_int($id)) {
                        $used[$kind][$id] = true;
                    }
                }
            } elseif (is_array($value)) {
                $this->collectReferences($value, $used);
            }
        }
    }

    /**
     * @param  class-string<Category|Tag>  $class
     * @param  list<int>|null  $ids
     * @return list<array<string, mixed>>
     */
    private function terms(string $class, ?array $ids = null): array
    {
        return $class::query()->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))->orderBy('id')->get()
            ->map(fn (Category|Tag $term) => $term->only(['id', 'name', 'slug', 'description', 'seo']))
            ->values()->all();
    }

    /**
     * @param  list<int>|null  $ids
     * @return list<array<string, mixed>>
     */
    private function media(bool $withMedia, ?array $ids = null): array
    {
        return Media::query()->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))->orderBy('id')->get()
            ->map(fn (Media $m) => [
                'id' => $m->id,
                'filename' => $m->filename,
                'mime_type' => $m->mime_type,
                'extension' => $m->extension,
                'alt_text' => $m->alt_text,
                'caption' => $m->caption,
                'visibility' => $m->visibility->value,
                ...($m->awaits_approval ? ['awaits_approval' => true] : []),
                'checksum' => $m->checksum,
                'file' => $withMedia ? "media/{$m->id}.{$m->extension}" : null,
            ])
            ->values()->all();
    }

    /**
     * @param  list<int>|null  $ids
     * @return list<array<string, mixed>>
     */
    private function forms(?array $ids = null): array
    {
        return Form::query()->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))->orderBy('id')->get()
            ->map(fn (Form $f) => ['id' => $f->id, ...$f->only(ExportFormat::FORM_FIELDS)])
            ->values()->all();
    }

    /**
     * @param  array<int>|null  $ids
     * @return list<array<string, mixed>>
     */
    private function sections(?array $ids = null): array
    {
        return ReusableSection::query()->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))
            ->with(['draftVersion', 'publishedVersion'])->orderBy('id')->get()
            ->map(fn (ReusableSection $s) => [
                'id' => $s->id,
                'name' => $s->name,
                'description' => $s->description,
                ...$this->versions($s->publishedVersion, $s->draftVersion, fn (array $snapshot) => $snapshot['blocks'] ?? []),
            ])
            ->values()->all();
    }

    /**
     * @param  class-string<VersionedModel>  $class
     * @param  list<int>|null  $ids
     * @return list<array<string, mixed>>
     */
    private function items(string $class, ?array $ids = null): array
    {
        return $class::query()->when($ids !== null, fn ($query) => $query->whereIn('id', $ids))
            ->with(['draftVersion', 'publishedVersion'])->orderBy('id')->get()
            ->map(fn (VersionedModel $item) => [
                'id' => $item->getKey(),
                'archived' => $item->archived_at !== null,
                ...($item instanceof Post ? ['comments_enabled' => $item->comments_enabled] : []),
                ...$this->versions($item->publishedVersion, $item->draftVersion, fn (array $snapshot) => $this->drafts->inputFromSnapshot($snapshot)),
            ])
            ->values()
            ->all();
    }

    /**
     * Definitions of collections, by ID or by key.
     *
     * @param  array<int>|null  $ids  Every collection when null.
     * @param  array<string>  $keys
     * @return list<array<string, mixed>>
     */
    private function collections(?array $ids = null, array $keys = []): array
    {
        return ContentCollection::query()->with('schema')
            ->when($ids !== null, fn ($query) => $query->where(fn ($q) => $q->whereIn('id', $ids)->orWhereIn('key', $keys)))
            ->orderBy('id')->get()
            ->map(fn (ContentCollection $collection) => [
                ...$collection->only(['id', 'key', 'kind', 'name', 'singular', 'description', 'path', 'layout_section_id']),
                'app' => $collection->app(),
                'fields' => $collection->fields(),
            ])
            ->values()->all();
    }

    /**
     * Entries with the values of fields their collection has now. Pictures
     * and files in fields are written as {"media_id": 12}, and links to other
     * entries as {"entry_ids": [4]}, so they are followed like any other.
     * Records are members' own data and stay behind.
     *
     * @param  list<int>|null  $collections
     * @return list<array<string, mixed>>
     */
    private function entries(?array $collections = null): array
    {
        return Entry::query()->when($collections !== null, fn ($query) => $query->whereIn('collection_id', $collections))
            ->with(['draftVersion', 'publishedVersion', 'collection.schema'])->orderBy('id')->get()
            ->map(fn (Entry $entry) => [
                'id' => $entry->getKey(),
                'collection_id' => $entry->collection_id,
                'archived' => $entry->archived_at !== null,
                ...$this->versions($entry->publishedVersion, $entry->draftVersion, function (array $snapshot) use ($entry): array {
                    $input = $this->drafts->inputFromSnapshot($snapshot);
                    unset($input['blocks'], $input['fields_version']);
                    $input['values'] = [];

                    foreach ($entry->collection->fields() as $field) {
                        $value = $snapshot['values'][$field['key']] ?? null;
                        $type = EntryFieldType::from($field['type']);
                        $input['values'][$field['key']] = match (true) {
                            is_int($value) && $type->isMedia() => ['media_id' => $value],
                            is_array($value) && $type === EntryFieldType::Relationship => ['entry_ids' => $value],
                            default => $value,
                        };
                    }

                    return $input;
                }),
            ])
            ->values()->all();
    }

    /**
     * Keys of the collections this content needs: the ones its blocks show
     * and the ones its fields link to.
     *
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     */
    private function namedCollections(array $data): array
    {
        $type = $data['type'] ?? null;
        $key = match (true) {
            $type === 'collection_list' || in_array($type, AppBlocks::TYPES, true) => $data['data']['collection'] ?? null,
            $type === EntryFieldType::Relationship->value => $data['target'] ?? null,
            // An automation that adds a record.
            $type === 'create' => $data['collection'] ?? null,
            default => null,
        };
        $keys = is_string($key) ? [$key] : [];

        foreach ($data as $value) {
            if (is_array($value)) {
                array_push($keys, ...$this->namedCollections($value));
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * Keys of the app roles that pages, blocks and access rules speak of.
     *
     * @param  array<array-key, mixed>  $data
     * @return list<string>
     */
    private function namedRoles(array $data): array
    {
        $keys = array_values(array_filter((array) ($data['app_roles'] ?? []), is_string(...)));

        foreach ($data as $value) {
            if (is_array($value)) {
                array_push($keys, ...$this->namedRoles($value));
            } elseif (is_string($value) && preg_match('/^role:([a-z][a-z0-9_]*)$/', $value, $match) === 1) {
                $keys[] = $match[1];
            }
        }

        return array_values(array_unique($keys));
    }

    /**
     * @param  list<string>|null  $keys  Every role when null.
     * @return list<array<string, mixed>>
     */
    private function roles(?array $keys = null): array
    {
        return AppRole::query()->when($keys !== null, fn ($query) => $query->whereIn('key', $keys))->orderBy('id')->get()
            ->map(fn (AppRole $role) => $role->only(['key', 'name', 'description', 'joinable']))
            ->values()->all();
    }

    /**
     * Automations by the names of things: pages by their address, and staff
     * only as "staff", since accounts never travel.
     *
     * @param  list<string>|null  $collections  Keys. All when null.
     * @return list<array<string, mixed>>
     */
    private function automations(?array $collections = null): array
    {
        return Automation::query()->with(['collection', 'version'])->orderBy('id')->get()
            ->filter(fn (Automation $automation) => $automation->version !== null && ($collections === null || in_array($automation->collection->key, $collections, true)))
            ->map(function (Automation $automation): array {
                $definition = (array) $automation->version?->definition;

                foreach ($definition['actions'] as &$action) {
                    if (isset($action['to'])) {
                        $action['to'] = array_values(array_unique(array_map(fn (string $person) => str_starts_with($person, 'staff:') ? 'staff' : $person, $action['to'])));
                        $action['page'] = $action['page_id'] === null ? null : Page::query()->live()->whereKey($action['page_id'])->value('published_slug');
                        unset($action['page_id']);
                    }
                }

                return ['key' => $automation->key, 'name' => $automation->name, 'collection' => $automation->collection->key, 'definition' => $definition];
            })->values()->all();
    }

    /**
     * Whether the file holds anything a website without apps would misread.
     *
     * @param  array<string, mixed>  $content
     */
    private function usesApps(array $content): bool
    {
        foreach ($content['collections'] as $collection) {
            if ($collection['kind'] === ContentCollection::KIND_RECORD || $collection['app'] !== AppSettings::complete($collection['kind'], [])
                || in_array(EntryFieldType::Relationship->value, array_column($collection['fields'], 'type'), true)) {
                return true;
            }
        }

        return $content['app_roles'] !== [] || $content['automations'] !== [] || $this->isForMembers([$content['pages'], $content['posts'], $content['sections']]);
    }

    /**
     * Whether any page is an app screen, or any block is for some visitors only.
     *
     * @param  array<array-key, mixed>  $data
     */
    private function isForMembers(array $data): bool
    {
        if (($data['visibility'] ?? null) === ContentVisibility::SignedIn->value || in_array($data['type'] ?? null, AppBlocks::TYPES, true) || isset($data['settings']['audience'])) {
            return true;
        }

        foreach ($data as $value) {
            if (is_array($value) && $this->isForMembers($value)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Approved and waiting comments on the exported posts: who wrote them (by
     * name), what they said, and when. Email addresses, IP addresses, browsers
     * and accounts stay behind, as do spam and trashed comments.
     *
     * @return list<array<string, mixed>>
     */
    private function comments(): array
    {
        return Comment::query()
            ->whereIn('status', [CommentStatus::Approved, CommentStatus::Pending])
            ->whereIn('post_id', Post::query()->select('id'))
            ->orderBy('id')
            ->get()
            ->map(fn (Comment $comment) => [
                'id' => $comment->id,
                'post_id' => $comment->post_id,
                'parent_id' => $comment->parent_id,
                'author_name' => $comment->author_name,
                'body' => $comment->body,
                'status' => $comment->status->value,
                'created_at' => $comment->created_at->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * The live version, and the draft only when it differs from it.
     *
     * @param  callable(array<string, mixed>): mixed  $shape
     * @return array{published: mixed, draft: mixed}
     */
    private function versions(?ContentVersion $published, ?ContentVersion $draft, callable $shape): array
    {
        return [
            'published' => $published === null ? null : $shape($published->content),
            'draft' => $draft === null || $draft->is($published) ? null : $shape($draft->content),
        ];
    }

    /**
     * @return array<string, array{value: string, type: string}>
     */
    private function settings(): array
    {
        return Setting::query()->whereIn('key', ExportFormat::SETTINGS)->orderBy('key')->get()
            ->mapWithKeys(fn (Setting $setting) => [$setting->key => ['value' => (string) $setting->value, 'type' => (string) $setting->type]])
            ->all();
    }

    private function json(mixed $value): string
    {
        return json_encode($value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    }
}
