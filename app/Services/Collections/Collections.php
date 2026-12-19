<?php

namespace App\Services\Collections;

use App\Enums\ContentVisibility;
use App\Jobs\RebuildCollectionIndex;
use App\Models\AppNotification;
use App\Models\AppRecord;
use App\Models\CollectionLink;
use App\Models\CollectionSchema;
use App\Models\ContentCollection;
use App\Models\ContentVersion;
use App\Models\Entry;
use App\Models\Page;
use App\Models\Post;
use App\Models\ReusableSection;
use App\Models\User;
use App\Services\Apps\AccessRules;
use App\Services\Apps\AppSettings;
use App\Services\Apps\Records;
use App\Services\Apps\RecordTotals;
use App\Services\Audit\AuditLogger;
use App\Services\Automations\Automations;
use App\Services\Content\ContentDraftService;
use App\Services\Content\ContentValidator;
use App\Services\Content\ReusableSections;
use App\Services\Search\SearchIndex;
use App\Services\Website\PublicCache;
use App\Support\ReservedSlugs;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Creating and changing collections. Changing the fields adds a schema
 * version and refreshes what lists read; entries themselves are never
 * rewritten, so nothing somebody typed is lost.
 */
class Collections
{
    /** Collections with more live entries than this are refreshed in the background. */
    public const REBUILD_AT_ONCE = 200;

    private const MAX_PATH_SEGMENTS = 4;

    /** Blocks that name a collection. */
    public const BLOCKS = ['collection_list', 'record_form', 'record_list', 'record_detail', 'record_numbers', 'record_chart'];

    public function __construct(
        private readonly EntryFields $fields,
        private readonly EntryIndex $index,
        private readonly EntryLayout $layout,
        private readonly ReservedSlugs $reserved,
        private readonly AuditLogger $audit,
        private readonly AppSettings $app,
    ) {}

    /**
     * @param  array{key?: string|null, kind?: mixed, name?: mixed, singular?: mixed, description?: mixed, path?: mixed, fields?: array<array-key, mixed>, app?: array<string, mixed>}  $data
     *
     * @throws ValidationException
     */
    public function create(User $actor, array $data): ContentCollection
    {
        Gate::forUser($actor)->authorize('create', ContentCollection::class);

        $kind = ($data['kind'] ?? null) === ContentCollection::KIND_RECORD ? ContentCollection::KIND_RECORD : ContentCollection::KIND_CONTENT;
        $attributes = $this->attributes($data, null, $kind);
        $fields = $this->fields->define($data['fields'] ?? [], records: $kind === ContentCollection::KIND_RECORD);
        $this->checkLinks($kind, $fields);
        $this->app->checkFieldRules($kind, $fields);
        $app = $this->app->define($kind, $fields, (array) ($data['app'] ?? []));

        return DB::transaction(function () use ($actor, $data, $attributes, $fields, $kind, $app): ContentCollection {
            $collection = new ContentCollection;
            $collection->forceFill([
                ...$attributes,
                'key' => $this->key($data['key'] ?? null, $attributes['name']),
                'kind' => $kind,
                'app' => $app,
                'created_by' => $actor->getKey(),
            ])->save();

            $this->writeSchema($actor, $collection, $fields);
            $this->audit->record('collection.created', $actor, $collection, ['name' => $collection->name]);

            return $collection->fresh(['schema', 'layout']) ?? $collection;
        });
    }

    /**
     * @param  array{name?: mixed, singular?: mixed, description?: mixed, path?: mixed, fields?: array<array-key, mixed>, app?: array<string, mixed>}  $data  App settings stay as they are when left out.
     *
     * @throws ValidationException
     */
    public function update(User $actor, ContentCollection $collection, array $data): ContentCollection
    {
        Gate::forUser($actor)->authorize('update', $collection);

        $kind = (string) $collection->kind;
        $attributes = $this->attributes($data, $collection, $kind);
        $fields = $this->fields->define($data['fields'] ?? [], $this->usedKeys($collection), $collection->holdsRecords());
        $this->checkLinks($kind, $fields);
        $this->app->checkFieldRules($kind, $fields);
        $before = $collection->app();
        $app = $this->app->define($kind, $fields, (array) ($data['app'] ?? $this->surviving($before, $fields)));
        $this->checkStatuses($collection, $app['statuses']);
        $attributes['app'] = $app;
        $fieldsChanged = $fields != $collection->fields();
        $moved = $attributes['path'] !== $collection->path;
        $hides = $collection->holdsRecords() && ($app['title_field'] !== $before['title_field'] || array_diff(self::openKeys($collection->fields()), self::openKeys($fields)) !== []);

        $collection = DB::transaction(function () use ($actor, $collection, $attributes, $fields, $fieldsChanged, $moved, $hides): ContentCollection {
            if ($moved) {
                // Old addresses keep working (CollectionPaths::movedTo()); the new one is not "former" any more.
                $former = array_diff([...(array) $collection->former_paths, $collection->path], [$attributes['path'], null]);
                $attributes['former_paths'] = array_values(array_unique($former)) ?: null;
            }

            $collection->forceFill($attributes)->save();

            if ($fieldsChanged) {
                $this->writeSchema($actor, $collection, $fields);
            }

            if ($hides) {
                // Gone at once, however long it takes to write the new ones: names and search must not tell what is hidden now.
                $collection->records()->toBase()->update(['label' => null, 'search_text' => '']);
            }

            $this->audit->record('collection.updated', $actor, $collection, ['name' => $collection->name, 'fields_changed' => $fieldsChanged]);

            return $collection->fresh(['schema', 'layout']) ?? $collection;
        });

        if ($collection->holdsRecords()) {
            if ($fieldsChanged || $app['title_field'] !== $before['title_field']) {
                $this->refreshRecords($collection);
            }
        } elseif ($fieldsChanged || $moved) {
            $this->refresh($collection);
        }

        app(PublicCache::class)->flush();

        return $collection;
    }

    /**
     * Delete a collection with its entries and their history.
     *
     * @throws ValidationException While entries are still live.
     */
    public function delete(User $actor, ContentCollection $collection): void
    {
        Gate::forUser($actor)->authorize('delete', $collection);

        if ($collection->entries()->live()->exists()) {
            throw ValidationException::withMessages(['collection' => 'Some entries are still on the website. Unpublish them first.']);
        }

        $linked = ContentCollection::query()->with('schema')->whereKeyNot($collection->getKey())->get()
            ->filter(fn (ContentCollection $other) => in_array($collection->key, array_column($other->fields(), 'target'), true));

        if ($linked->isNotEmpty()) {
            throw ValidationException::withMessages(['collection' => 'Other collections link to it: '.$linked->pluck('name')->implode(', ').'. Remove those fields first.']);
        }

        DB::transaction(function () use ($actor, $collection): void {
            $removing = [];
            $collection->records()->lazyById(200)->each(function (AppRecord $record) use ($collection, &$removing): void {
                app(Records::class)->remove($record->setRelation('collection', $collection), force: true, removing: $removing);
            });

            $ids = $collection->entries()->withTrashed()->pluck('id')->all();
            $this->purgeEntries($ids);

            $this->audit->record('collection.deleted', $actor, $collection, ['name' => $collection->name, 'entries' => count($ids)]);
            $collection->delete();
        });

        app(PublicCache::class)->flush();
    }

    /**
     * Make an entry belong to somebody else, such as the employer a job
     * was added for. Who may do what with their own is in the collection's
     * access rules.
     */
    public function giveTo(User $actor, Entry $entry, User $owner): void
    {
        Gate::forUser($actor)->authorize('update', $entry);

        $entry->forceFill(['author_id' => $owner->getKey()])->save();
        $this->audit->record('entry.owner_changed', $actor, $entry, ['owner_id' => $owner->getKey()]);
    }

    /**
     * Delete entries with every version of them, for good. Runs in the
     * caller's transaction.
     *
     * @param  list<int>  $ids
     */
    public function purgeEntries(array $ids): void
    {
        foreach (array_chunk($ids, 200) as $chunk) {
            Entry::query()->withTrashed()->whereKey($chunk)->toBase()->update([
                'draft_version_id' => null, 'published_version_id' => null, 'scheduled_version_id' => null,
            ]);
            $versions = ContentVersion::query()->where('versionable_type', Entry::contentType())->whereIn('versionable_id', $chunk);
            (clone $versions)->toBase()->update(['restored_from_id' => null]);
            $versions->delete();
            DB::table('content_plan')->where('content_type', Entry::contentType())->whereIn('content_id', $chunk)->delete();
            CollectionLink::query()->where('source_type', Entry::contentType())->whereIn('source_id', $chunk)->delete();
            AppNotification::forget(Entry::contentType(), $chunk);
            Entry::query()->withTrashed()->whereKey($chunk)->toBase()->delete();

            // Deleted in bulk, so no event takes them out of the search.
            foreach ($chunk as $id) {
                app(SearchIndex::class)->remove(Entry::contentType(), $id);
            }
        }
    }

    // ---------------------------------------------------------------------
    // Pages
    // ---------------------------------------------------------------------

    /**
     * The collection's entry layout, made from the plain one when it has
     * none. Entries use it once it is published.
     */
    public function ensureLayout(User $actor, ContentCollection $collection): ReusableSection
    {
        Gate::forUser($actor)->authorize('update', $collection);

        if ($collection->layout !== null) {
            return $collection->layout;
        }

        $section = app(ReusableSections::class)->create(
            $actor,
            mb_substr($collection->name.': entry page', 0, 120),
            $this->layout->starter(),
            "The layout of every {$collection->singular} page.",
        );
        $collection->forceFill(['layout_section_id' => $section->getKey()])->save();
        $collection->setRelation('layout', $section);

        return $section;
    }

    /**
     * A draft page that lists the collection, at the collection's address.
     */
    public function createListPage(User $actor, ContentCollection $collection): Page
    {
        $fields = $collection->publicFields();

        /** @var Page */
        return app(ContentDraftService::class)->create($actor, Page::class, [
            'title' => $collection->name,
            'slug' => $collection->path ?? Str::slug($collection->name),
            'blocks' => [[
                'type' => 'collection_list',
                'data' => [
                    'collection' => $collection->key,
                    'field_keys' => array_slice(array_keys(array_filter($fields, fn (array $field) => ! in_array($field['type'], ['rich_text', 'image', 'file'], true))), 0, 3),
                    'search' => true,
                    'filter_keys' => array_slice(array_keys(array_filter($fields, fn (array $field) => $field['filterable'])), 0, 4),
                    'sort_choice' => true,
                    'paginate' => true,
                ],
            ]],
        ], 'Created for the collection');
    }

    /**
     * A draft page where members work with the collection: the one they
     * opened, their list, and the form to add another.
     */
    public function createMemberPage(User $actor, ContentCollection $collection): Page
    {
        $fields = array_keys(array_filter($collection->publicFields(), fn (array $field) => ! in_array($field['type'], ['rich_text', 'image', 'file'], true)));
        $name = mb_strtolower($collection->name);
        $one = mb_strtolower($collection->singular);

        /** @var Page */
        return app(ContentDraftService::class)->create($actor, Page::class, [
            'title' => mb_substr("My {$name}", 0, 200),
            'slug' => Str::slug("my-{$collection->name}") ?: 'my-'.$collection->key,
            'visibility' => ContentVisibility::SignedIn->value,
            'blocks' => [
                ['type' => 'record_detail', 'data' => ['collection' => $collection->key]],
                ['type' => 'record_list', 'data' => [
                    'collection' => $collection->key, 'variant' => 'table', 'scope' => 'mine',
                    'field_keys' => array_slice($fields, 0, 3), 'paginate' => true, 'empty_text' => "You have no {$name} yet.",
                ]],
                ['type' => 'record_form', 'data' => ['collection' => $collection->key, 'heading' => "New {$one}", 'submit_label' => $collection->holdsRecords() ? 'Save' : 'Send for approval']],
            ],
        ], 'Created for the collection');
    }

    /**
     * A draft page with the collection's numbers and charts.
     */
    public function createDashboardPage(User $actor, ContentCollection $collection): Page
    {
        $name = mb_strtolower($collection->name);
        $statuses = array_slice($collection->app()['statuses'], 0, 2);
        $block = fn (string $type, array $data): array => ['type' => $type, 'data' => ['collection' => $collection->key] + $data];

        /** @var Page */
        return app(ContentDraftService::class)->create($actor, Page::class, [
            'title' => mb_substr("{$collection->name} dashboard", 0, 200),
            'slug' => Str::slug("{$collection->name}-dashboard") ?: $collection->key.'-dashboard',
            'visibility' => ContentVisibility::SignedIn->value,
            'blocks' => [
                $block('record_numbers', ['items' => [
                    ['label' => "All {$name}", 'measure' => 'count'],
                    ['label' => 'New this month', 'measure' => 'count', 'period' => 'month', 'date' => RecordTotals::MADE],
                    ...array_map(fn (array $status) => ['label' => $status['label'], 'measure' => 'count', 'status' => $status['key']], $statuses),
                ]]),
                $block('record_chart', ['heading' => "{$collection->name} by month", 'group' => RecordTotals::MADE, 'unit' => 'month', 'steps' => 12]),
                ...($statuses === [] ? [] : [$block('record_chart', ['heading' => "{$collection->name} by status", 'group' => RecordTotals::STATUS])]),
            ],
        ], 'Created for the collection');
    }

    /**
     * Where lists of the collection are shown: pages, posts and sections
     * whose live or draft version holds one.
     *
     * @return list<array{title: string, live: bool, keys: list<string>}>
     */
    public function usage(ContentCollection $collection): array
    {
        $usage = [];

        foreach ([Page::class => 'draft_title', Post::class => 'draft_title', ReusableSection::class => 'name'] as $class => $column) {
            $class::query()->with(['draftVersion', 'publishedVersion'])
                ->where(fn ($query) => $query
                    ->whereHas('draftVersion', fn ($q) => $q->where('content', 'like', '%"'.$collection->key.'"%'))
                    ->orWhereHas('publishedVersion', fn ($q) => $q->where('content', 'like', '%"'.$collection->key.'"%')))
                ->get()
                ->each(function (Page|Post|ReusableSection $item) use ($collection, $column, &$usage): void {
                    $live = $this->listKeys((array) $item->publishedVersion?->get('blocks', []), $collection->key);
                    $draft = $this->listKeys((array) $item->draftVersion?->get('blocks', []), $collection->key);

                    if ($live !== null || $draft !== null) {
                        $title = (string) $item->getAttribute($column);
                        $usage[] = ['title' => $title ?: 'Untitled', 'live' => $live !== null, 'keys' => array_values(array_unique([...$live ?? [], ...$draft ?? []]))];
                    }
                });
        }

        return $usage;
    }

    /**
     * Field keys used by lists of the collection in these blocks, or null
     * when there is no such list.
     *
     * @param  array<int, mixed>  $blocks
     * @return list<string>|null
     */
    private function listKeys(array $blocks, string $collection): ?array
    {
        $keys = null;

        foreach ($blocks as $block) {
            $data = is_array($block) && is_array($block['data'] ?? null) ? $block['data'] : [];

            if (in_array($block['type'] ?? null, self::BLOCKS, true) && ($data['collection'] ?? null) === $collection) {
                $keys = [...$keys ?? [], ...(array) ($data['field_keys'] ?? []), ...(array) ($data['filter_keys'] ?? []), explode(':', (string) ($data['sort'] ?? ''))[0], ...self::totalKeys($data)];
            }

            foreach ((array) ($data['columns'] ?? []) as $column) {
                $inner = is_array($column) ? $this->listKeys((array) ($column['blocks'] ?? []), $collection) : null;
                $keys = $inner === null ? $keys : [...$keys ?? [], ...$inner];
            }
        }

        return $keys;
    }

    /**
     * Field keys that numbers and charts count by.
     *
     * @param  array<string, mixed>  $data
     * @return list<string>
     */
    private static function totalKeys(array $data): array
    {
        $keys = [$data['field'] ?? null, $data['group'] ?? null];

        foreach ((array) ($data['items'] ?? []) as $item) {
            array_push($keys, $item['field'] ?? null, $item['date'] ?? null);
        }

        return array_values(array_filter($keys, is_string(...)));
    }

    /**
     * What saving these fields would do to live entries and pages, in
     * words, for the editor to confirm. Empty when nothing is affected.
     *
     * @param  array<array-key, mixed>  $fields
     * @return list<string>
     *
     * @throws ValidationException
     */
    public function impact(ContentCollection $collection, array $fields): array
    {
        $new = array_column($this->fields->define($fields, $this->usedKeys($collection), $collection->holdsRecords()), null, 'key');
        $old = array_column($collection->fields(), null, 'key');

        if ($new == $old) {
            return [];
        }

        $removed = array_diff_key($old, $new);
        $hidden = array_filter($new, fn (array $field) => ! $field['public'] && ($old[$field['key']]['public'] ?? false));
        $shown = array_filter($new, fn (array $field) => $field['public'] && ! ($old[$field['key']]['public'] ?? true));
        $missing = [];
        $orphaned = [];
        $filled = [];

        $items = $collection->holdsRecords() ? $collection->records() : $collection->entries()->live()->with('publishedVersion');
        $items->lazyById(200)->each(function (Entry|AppRecord $item) use ($new, $old, $removed, &$missing, &$orphaned, &$filled): void {
            $values = $item instanceof AppRecord ? $item->values : (array) $item->publishedVersion?->get('values', []);

            foreach ($new as $key => $field) {
                $value = $values[$key] ?? $field['default'];

                if ($field['required'] && ! ($old[$key]['required'] ?? false) && $field['type'] !== 'boolean' && blank($value)) {
                    $missing[$key] = ($missing[$key] ?? 0) + 1;
                }

                if ($field['type'] === 'choice' && filled($value) && ! in_array($value, array_column($field['options'], 'value'), true)) {
                    $orphaned[$key] = ($orphaned[$key] ?? 0) + 1;
                }
            }

            foreach ($removed as $key => $field) {
                $filled[$key] = ($filled[$key] ?? 0) + (filled($values[$key] ?? null) ? 1 : 0);
            }
        });

        $usage = $this->usage($collection);
        $records = $collection->holdsRecords();
        $entries = fn (int $count) => $records ? $count.' '.($count === 1 ? 'record' : 'records') : $count.' live '.($count === 1 ? 'entry' : 'entries');
        $lines = [];

        foreach ([...$removed, ...$hidden] as $key => $field) {
            $places = array_column(array_filter($usage, fn (array $use) => in_array($key, $use['keys'], true)), 'title');
            $lines[] = "“{$field['label']}” ".(isset($removed[$key]) ? 'is removed from '.$entries($filled[$key] ?? 0).'. What was typed is kept, in case you bring it back.' : 'disappears from the website.')
                .($places === [] ? '' : ' Lists that use it: '.implode(', ', $places).'.');
        }

        if (($automations = app(Automations::class)->using($collection, array_map(strval(...), array_keys($removed)))) !== []) {
            $lines[] = 'These automations use what you remove and will not work until you change them: '.implode(', ', $automations).'.';
        }

        foreach ($shown as $key => $field) {
            $lines[] = "“{$field['label']}” was private. ".($records ? 'Members who can open a record will see what is in it.' : 'Visitors will see what is in it.');
        }

        foreach ($missing as $key => $count) {
            $lines[] = "“{$new[$key]['label']}” is now required and empty in ".$entries($count).($records ? '. They stay as they are until somebody changes them.' : '. They stay live, but need it before they can be published again.');
        }

        foreach ($orphaned as $key => $count) {
            $lines[] = "“{$new[$key]['label']}” loses a choice used by ".$entries($count).'. They show nothing for it until you choose again.';
        }

        return $lines;
    }

    // ---------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $data
     * @return array{name: string, singular: string, description: string|null, path: string|null}
     */
    private function attributes(array $data, ?ContentCollection $collection, string $kind): array
    {
        // Records have no address of their own.
        $path = $kind === ContentCollection::KIND_RECORD ? '' : trim((string) ($data['path'] ?? ''), " /\t");

        $validated = Validator::make([
            'name' => trim((string) ($data['name'] ?? '')),
            'singular' => trim((string) ($data['singular'] ?? '')),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'path' => $path === '' ? null : $path,
        ], [
            'name' => ['required', 'string', 'max:80'],
            'singular' => ['required', 'string', 'max:80'],
            'description' => ['nullable', 'string', 'max:255'],
            'path' => ['nullable', 'string', 'max:120', 'regex:'.ContentValidator::PAGE_SLUG_PATTERN,
                Rule::unique('content_collections', 'path')->ignore($collection?->getKey()),
                function (string $attribute, mixed $value, callable $fail) use ($collection): void {
                    if (substr_count((string) $value, '/') >= self::MAX_PATH_SEGMENTS) {
                        $fail('Use at most '.self::MAX_PATH_SEGMENTS.' parts in the address.');
                    } elseif ($this->reserved->isReserved((string) $value)) {
                        $fail('This address is reserved by the application.');
                    } elseif ($collection !== null && $value !== $collection->path && ($hidden = $this->hiddenEntries($collection, (string) $value)) > 0) {
                        $fail($hidden === 1 ? 'A page under this address would hide one of the entries.' : "Pages under this address would hide {$hidden} of the entries.");
                    }
                }],
        ], [
            'path.regex' => 'Use lowercase letters, numbers and dashes, with / between parts, such as directory/properties.',
            'path.unique' => 'Another collection already uses this address.',
        ], ['singular' => 'name for one entry', 'path' => 'address'])->validate();

        return [
            'name' => $validated['name'],
            'singular' => $validated['singular'],
            'description' => $validated['description'] ?? null,
            'path' => $validated['path'] ?? null,
        ];
    }

    private function hiddenEntries(ContentCollection $collection, string $path): int
    {
        $pages = Page::query()->live()->where('published_slug', 'like', $path.'/%')->pluck('published_slug')
            ->map(fn (string $slug) => mb_substr($slug, mb_strlen($path) + 1));

        return $pages->isEmpty() ? 0 : $collection->entries()->live()->whereIn('published_slug', $pages)->count();
    }

    private function key(?string $key, string $name): string
    {
        if ($key !== null && preg_match(EntryFields::KEY_PATTERN, $key) && ContentCollection::query()->where('key', $key)->doesntExist()) {
            return $key;
        }

        $base = Str::limit(trim((string) preg_replace('/^[^a-z]+/', '', Str::slug($name, '_')), '_'), 36, '') ?: 'collection';
        $key = $base;

        for ($n = 2; ContentCollection::query()->where('key', $key)->exists(); $n++) {
            $key = "{$base}_{$n}";
        }

        return $key;
    }

    /**
     * The type of every field key the collection has ever had.
     *
     * @return array<string, string>
     */
    private function usedKeys(ContentCollection $collection): array
    {
        return $collection->schemas()->orderBy('version')->get()
            ->flatMap(fn (CollectionSchema $schema) => array_combine(array_column($schema->fields, 'key'), array_map(EntryFields::typeKey(...), $schema->fields)))
            ->all();
    }

    /**
     * Links must point at a collection that exists. Published entries link
     * only to other published entries: a link to a record would be private.
     *
     * @param  list<array<string, mixed>>  $fields
     */
    private function checkLinks(string $kind, array $fields): void
    {
        $targets = ContentCollection::query()->whereIn('key', array_filter(array_column($fields, 'target')))->pluck('kind', 'key');
        $errors = [];

        foreach ($fields as $index => $field) {
            if ($field['target'] === null) {
                continue;
            }

            $target = $targets[$field['target']] ?? null;

            if ($target === null) {
                $errors["fields.{$index}.target"][] = 'This collection no longer exists. Choose another.';
            } elseif ($kind === ContentCollection::KIND_CONTENT && $target === ContentCollection::KIND_RECORD) {
                $errors["fields.{$index}.target"][] = 'Published entries can only link to other published entries.';
            } elseif ($target === ContentCollection::KIND_CONTENT && $field['on_delete'] === 'delete') {
                $errors["fields.{$index}.on_delete"][] = 'Entries go to the bin first, so nothing is deleted with them. Choose another.';
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Settings without what a removed field took with it, for callers that
     * change the fields alone.
     *
     * @param  array<string, mixed>  $app
     * @param  list<array<string, mixed>>  $fields
     * @return array<string, mixed>
     */
    private function surviving(array $app, array $fields): array
    {
        $keys = array_column($fields, 'key');
        $known = ['everyone', ...array_keys(AccessRules::options(ContentCollection::KIND_RECORD, $fields, 'change'))];
        $kept = fn (array $rules) => array_values(array_intersect($rules, $known));
        $app['access'] = array_map($kept, $app['access']);
        $app['moves'] = array_map(fn (array $move) => [...$move, 'by' => $kept($move['by'])], $app['moves']);
        $app['title_field'] = in_array($app['title_field'], $keys, true) ? $app['title_field'] : null;

        return $app;
    }

    /**
     * A status that records have cannot go.
     *
     * @param  list<array<string, mixed>>  $statuses
     */
    private function checkStatuses(ContentCollection $collection, array $statuses): void
    {
        $removed = array_diff_key(array_column($collection->app()['statuses'], 'label', 'key'), array_column($statuses, 'label', 'key'));

        foreach ($removed as $key => $label) {
            $count = $collection->records()->where('status', $key)->count();

            if ($count > 0) {
                throw ValidationException::withMessages(['app.statuses' => "“{$label}” is the status of {$count} ".($count === 1 ? 'record' : 'records').'. Move '.($count === 1 ? 'it' : 'them').' on first.']);
            }
        }
    }

    /**
     * @param  list<array<string, mixed>>  $fields
     */
    private function writeSchema(User $actor, ContentCollection $collection, array $fields): void
    {
        $schema = CollectionSchema::query()->create([
            'collection_id' => $collection->getKey(),
            'version' => (int) $collection->schemas()->max('version') + 1,
            'fields' => $fields,
            'created_by' => $actor->getKey(),
        ]);

        $collection->forceFill(['active_schema_id' => $schema->getKey()])->save();
        $collection->setRelation('schema', $schema);
    }

    /**
     * Fields everybody who sees a record can find it by.
     *
     * @param  list<array<string, mixed>>  $fields
     * @return list<string>
     */
    private static function openKeys(array $fields): array
    {
        return array_column(array_filter($fields, fn (array $field) => $field['public'] && $field['searchable'] && $field['see'] === []), 'key');
    }

    private function refreshRecords(ContentCollection $collection): void
    {
        $collection->records()->count() <= self::REBUILD_AT_ONCE
            ? app(Records::class)->rebuild($collection)
            : RebuildCollectionIndex::dispatch($collection->getKey())->afterCommit();
    }

    private function refresh(ContentCollection $collection): void
    {
        if ($collection->entries()->live()->count() <= self::REBUILD_AT_ONCE) {
            $this->index->rebuild($collection);

            return;
        }

        RebuildCollectionIndex::dispatch($collection->getKey())->afterCommit();
    }
}
