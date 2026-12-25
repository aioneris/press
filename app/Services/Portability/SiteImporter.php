<?php

namespace App\Services\Portability;

use App\Enums\CommentStatus;
use App\Enums\ContentVisibility;
use App\Enums\MediaVisibility;
use App\Models\AppRole;
use App\Models\Automation;
use App\Models\Category;
use App\Models\Comment;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\Form;
use App\Models\Media;
use App\Models\Page;
use App\Models\Post;
use App\Models\ReusableSection;
use App\Models\Setting;
use App\Models\SubscriptionPlan;
use App\Models\Tag;
use App\Models\ThemePreset;
use App\Models\User;
use App\Models\VersionedModel;
use App\Services\Analytics\AnalyticsIntegrations;
use App\Services\Audit\AuditLogger;
use App\Services\Automations\Automations;
use App\Services\Automations\Outbox;
use App\Services\Collections\Collections;
use App\Services\Comments\Comments;
use App\Services\Content\ContentDraftService;
use App\Services\Content\ContentLinks;
use App\Services\Content\ContentPublisher;
use App\Services\Content\ContentValidator;
use App\Services\Content\ReusableSections;
use App\Services\Design\DesignDocument;
use App\Services\Design\SiteDesignService;
use App\Services\Design\ThemePresetLibrary;
use App\Services\Design\ThemePresets;
use App\Services\Forms\FormFields;
use App\Services\Media\MediaUploader;
use App\Services\Website\PublicCache;
use App\Support\Features;
use App\Support\SiteLanguages;
use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Imports an export archive into this website.
 *
 * Everything is added as new records with new IDs, and every reference in
 * the content (pictures, forms, categories, posts, sections, menu links)
 * is pointed at the new records. Existing content is only overwritten when
 * asked: otherwise a taken address is renamed or skipped. Categories and
 * tags with the same address are reused, and the design and settings are
 * only replaced when asked. Overwriting (OVERWRITE) puts the imported
 * content in the page or post that has the address, as a new version: it
 * keeps its ID, history, comments, password and menu links, and never goes
 * offline. All of it runs in one transaction. A dry run is the same import,
 * rolled back at the end, so its report is exactly what would happen.
 */
final class SiteImporter
{
    public const RENAME = 'rename';

    public const SKIP = 'skip';

    public const OVERWRITE = 'overwrite';

    /** Versioned content in an export, in the order it is imported. */
    private const ITEMS = ['posts' => Post::class, 'pages' => Page::class, 'entries' => Entry::class];

    /** @var array<string, array<int, int|null>> Old ID => new ID, by kind; null when this website has no match. */
    private array $map = [];

    /** @var array<string, array<int, true>> IDs the export holds but that are not imported yet. */
    private array $pending = [];

    /** @var array<string, array<int, int>> Old ID => ID of the page or post here that it replaces, by kind. */
    private array $replaces = [];

    private string $conflicts = self::RENAME;

    /** @var array<int, int> Old post ID => new ID, for posts this import created (not ones it kept). */
    private array $createdPosts = [];

    /** @var array<string, mixed> */
    private array $report = [];

    private ?string $context = null;

    public function __construct(
        private readonly ContentDraftService $drafts,
        private readonly ContentPublisher $publisher,
        private readonly ContentValidator $validator,
        private readonly ReusableSections $sections,
        private readonly SiteDesignService $design,
        private readonly ThemePresetLibrary $presets,
        private readonly MediaUploader $uploader,
        private readonly AuditLogger $audit,
        private readonly PlanTransfer $plans,
    ) {}

    /**
     * @param  array{dry_run?: bool, conflicts?: string, design?: bool, custom_css?: bool, settings?: bool, pricing?: bool}  $options
     * @return array{ok: bool, dry_run: bool, pricing: list<string>, created: array<string, int>, reused: array<string, int>, renamed: array<string, string>, updated: list<string>, unchanged: list<string>, skipped: list<string>, warnings: list<string>, errors: list<string>}
     *
     * @throws ImportException when the file is not a readable export
     */
    public function import(User $actor, string $path, array $options = []): array
    {
        Gate::forUser($actor)->authorize('modify', Setting::class);

        $options = [
            'dry_run' => (bool) ($options['dry_run'] ?? false),
            'conflicts' => in_array($options['conflicts'] ?? null, [self::SKIP, self::OVERWRITE], true) ? $options['conflicts'] : self::RENAME,
            'design' => (bool) ($options['design'] ?? false),
            'custom_css' => (bool) ($options['custom_css'] ?? false),
            'settings' => (bool) ($options['settings'] ?? false),
            'pricing' => (bool) ($options['pricing'] ?? false),
        ];

        if ($options['pricing'] && ! PlanTransfer::allowed($actor)) {
            throw new AuthorizationException('You may not change subscription plans.');
        }

        $archive = ExportArchive::open($path);
        $this->createdPosts = [];
        $this->pending = [];
        $this->replaces = ['post' => [], 'page' => [], 'entry' => []];
        $this->conflicts = $options['conflicts'];
        $this->map = ['media' => [], 'form' => [], 'category' => [], 'tag' => [], 'section' => [], 'post' => [], 'page' => [], 'collection' => [], 'entry' => []];
        $this->report = [
            'ok' => true, 'dry_run' => $options['dry_run'],
            'created' => ['pages' => 0, 'posts' => 0, 'sections' => 0, 'forms' => 0, 'media' => 0, 'categories' => 0, 'tags' => 0, 'theme_presets' => 0, 'comments' => 0, 'app_roles' => 0, 'collections' => 0, 'entries' => 0, 'automations' => 0],
            'reused' => ['media' => 0, 'categories' => 0, 'tags' => 0, 'forms' => 0, 'app_roles' => 0, 'collections' => 0, 'automations' => 0],
            // Plans and prices that are added or changed, in words.
            'pricing' => [],
            'renamed' => [], 'updated' => [], 'unchanged' => [], 'skipped' => [], 'warnings' => [], 'errors' => [],
        ];

        /** @var list<Media> $stored */
        $stored = [];

        try {
            DB::transaction(function () use ($actor, $archive, $options, &$stored): void {
                // What is imported did not just happen: no automation writes to anybody about it.
                app(Outbox::class)->quietly(fn () => $this->run($actor, $archive, $options, $stored));

                if ($this->report['errors'] !== [] || $options['dry_run']) {
                    throw new ImportRolledBack;
                }
            });
        } catch (ImportRolledBack) {
            $this->deleteFiles($stored);
        } catch (Throwable $e) {
            $this->deleteFiles($stored);

            throw $e;
        } finally {
            $archive->close();
        }

        $this->report['ok'] = $this->report['errors'] === [];

        if ($this->report['ok'] && ! $options['dry_run']) {
            app(PublicCache::class)->flush();
            $this->audit->record('site.imported', $actor, null, [
                'created' => array_filter($this->report['created']),
                'updated' => count($this->report['updated']),
                'skipped' => count($this->report['skipped']),
                'design' => $options['design'],
                'custom_css' => $options['custom_css'],
                'settings' => $options['settings'],
                'pricing' => $this->report['pricing'],
            ]);
        }

        return $this->report;
    }

    /**
     * @param  array{dry_run: bool, conflicts: string, design: bool, custom_css: bool, settings: bool, pricing: bool}  $options
     * @param  list<Media>  $stored
     */
    private function run(User $actor, ExportArchive $archive, array $options, array &$stored): void
    {
        $content = $archive->content;

        foreach (['sections' => 'section', 'posts' => 'post', 'pages' => 'page', 'entries' => 'entry'] as $group => $kind) {
            foreach ($content[$group] ?? [] as $item) {
                $this->pending[$kind][$item['id']] = true;
            }
        }

        $this->importMedia($actor, $archive, $content['media'], $stored);
        $this->importTerms(Category::class, 'category', 'categories', $content['categories']);
        $this->importTerms(Tag::class, 'tag', 'tags', $content['tags']);
        $this->importForms($actor, $content['forms']);
        $this->importPresets($actor, $content['theme_presets']);

        // Content may refer to content that comes later (a section listing
        // posts, a post holding a section). Those items are created first
        // with what can be resolved and completed once everything exists.
        $later = [];
        $this->importSections($actor, $content['sections'], $later);
        $this->importRoles($content['app_roles'] ?? []);
        $this->importCollections($actor, $content['collections'] ?? []);
        $slugs = $this->settleSlugs($content, $options['conflicts']);

        // What the content points at that is not in the file, where this website has it.
        foreach (['page' => Page::class, 'post' => Post::class] as $kind => $class) {
            foreach ($content['linked'][$kind] ?? [] as $linked) {
                $this->map[$kind][$linked['id']] ??= $this->itemAt($class, $linked['slug']);
            }
        }

        foreach ($content['linked']['category'] ?? [] as $linked) {
            $this->map['category'][$linked['id']] ??= Category::query()->where('slug', $linked['slug'])->value('id');
        }

        foreach ($content['linked']['entry'] ?? [] as $linked) {
            $within = ContentCollection::query()->where('key', $linked['collection'])->value('id');
            $this->map['entry'][$linked['id']] ??= $within === null ? null : $this->itemAt(Entry::class, $linked['slug'], $within);
        }

        $content['entries'] = $this->linkedFirst($content['entries'] ?? []);

        foreach (self::ITEMS as $group => $class) {
            foreach ($content[$group] ?? [] as $item) {
                $this->importItem($actor, $class, $group, $item, $slugs, $later);
            }
        }

        foreach ($later as $finish) {
            $finish();
        }

        $this->importComments($content['comments'] ?? []);
        $this->importAutomations($actor, $content['automations'] ?? []);

        if ($content['entries'] !== [] && ! Features::module('collections') && ! ($options['settings'] && ($content['settings'][Features::COLLECTIONS]['value'] ?? null) === 'true')) {
            $this->context = null;
            $this->warn('Collections are off on this website, so their entries do not show yet. Turn them on under Site Settings.');
        }

        $records = in_array(ContentCollection::KIND_RECORD, array_column($content['collections'] ?? [], 'kind'), true);

        if (($records || ($content['app_roles'] ?? []) !== []) && ! Features::apps() && ! ($options['settings'] && ($content['settings'][Features::APPS]['value'] ?? null) === 'true')) {
            $this->context = null;
            $this->warn('Apps are off on this website, so screens for members and their blocks do not show yet. Turn them on under Site Settings.');
        }

        if ($this->report['renamed'] !== []) {
            $this->context = null;
            $this->warn('Some pages or posts got new addresses. Links typed as addresses in buttons and text still point to the old ones; menus were updated.');
        }

        if ($options['design']) {
            $this->importDesign($actor, $content['design'], $options['custom_css']);
        }

        // Somebody chose to put these in the file: say so when they are not used.
        if (isset($content['linked'])) {
            $this->context = 'Not imported';

            if (! $options['design'] && array_filter($content['design']) !== []) {
                $this->warn('the file also has the design. Turn on “Replace the design” to use it.');
            }

            if (! $options['settings'] && $content['settings'] !== []) {
                $this->warn('the file also has public settings. Turn on “Replace public settings” to use them.');
            }
        }

        if (isset($content['pricing']) && ! $options['pricing']) {
            $this->context = 'Not imported';
            $this->warn('the file also has subscription plans and prices. Turn on “Update plans and prices” to use them.');
        }

        if ($options['settings']) {
            $this->importSettings($content['settings']);
        }

        if ($options['pricing']) {
            $this->importPricing($content['pricing'] ?? null);
        }
    }

    /**
     * @param  array<string, mixed>|null  $pricing
     */
    private function importPricing(?array $pricing): void
    {
        $this->context = 'Plans and prices';

        if ($pricing === null) {
            $this->warn('the file has none.');

            return;
        }

        if (($problem = $this->plans->whyNot($pricing)) !== null) {
            $this->report['errors'][] = $this->context.': '.$problem;

            return;
        }

        // The recommended one last, as there can only be one.
        foreach (collect($pricing['plans'])->sortBy('is_most_popular') as $item) {
            $this->context = 'Plan “'.$item['name'].'”';
            $this->attempt(function () use ($item, $pricing): void {
                ['new' => $new, 'changes' => $changes] = $this->plans->put($item, $pricing['currency']);

                if ($new) {
                    $this->report['pricing'][] = $item['name'].': new';
                } elseif ($changes !== []) {
                    $this->report['pricing'][] = $item['name'].': '.implode(', ', $changes);
                } else {
                    $this->report['unchanged'][] = $this->context;
                }
            });
        }

        $this->context = 'Plans and prices';

        $others = SubscriptionPlan::query()->whereNotIn('slug', array_column($pricing['plans'], 'slug'))->orderBy('sort_order')->pluck('name');

        if ($others->isNotEmpty()) {
            $this->warn('these plans are not in the file and stay as they are: '.$others->take(10)->implode(', ').($others->count() > 10 ? ' and '.($others->count() - 10).' more' : '').'.');
        }
    }

    // ---------------------------------------------------------------------
    // Records
    // ---------------------------------------------------------------------

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<Media>  $stored
     */
    private function importMedia(User $actor, ExportArchive $archive, array $items, array &$stored): void
    {
        foreach ($items as $item) {
            $this->context = 'Media “'.$item['filename'].'”';

            // The same file already in this library is reused, not copied.
            $existing = ($item['checksum'] ?? null) === null ? null : Media::query()->where('checksum', $item['checksum'])->value('id');

            if ($existing !== null) {
                $this->map['media'][$item['id']] = (int) $existing;
                $this->report['reused']['media']++;

                continue;
            }

            $contents = ($item['file'] ?? null) === null ? null : $archive->file($item['file']);

            if ($contents === null) {
                $this->warn('The file is not in the export, so content using it loses this picture or file.');

                continue;
            }

            $temp = tempnam(sys_get_temp_dir(), 'cp-import-');
            file_put_contents($temp, $contents);

            try {
                $media = $this->uploader->upload(
                    $actor,
                    new UploadedFile($temp, $item['filename'], null, null, true),
                    MediaVisibility::from($item['visibility']),
                    $item['alt_text'] ?? null,
                    $item['caption'] ?? null,
                );
                $stored[] = $media;

                if (($item['awaits_approval'] ?? false) && $media->visibility === MediaVisibility::Private) {
                    $media->forceFill(['awaits_approval' => true])->save();
                }

                $this->map['media'][$item['id']] = $media->getKey();
                $this->report['created']['media']++;
            } catch (ValidationException $e) {
                $this->warn('It was not imported: '.$e->validator->errors()->first().' Content using it loses this picture or file.');
            } finally {
                @unlink($temp);
            }
        }
    }

    /**
     * @param  class-string<Category|Tag>  $class
     * @param  list<array<string, mixed>>  $items
     */
    private function importTerms(string $class, string $kind, string $group, array $items): void
    {
        foreach ($items as $item) {
            $existing = $class::query()->where('slug', $item['slug'])->first();

            if ($existing !== null) {
                $this->map[$kind][$item['id']] = $existing->getKey();
                $this->report['reused'][$group]++;

                continue;
            }

            $term = $class::query()->create([
                'name' => $item['name'],
                'slug' => $item['slug'],
                'description' => $item['description'] ?? null,
                'seo' => $this->cleanSeo($item['seo'] ?? null),
            ]);
            $this->map[$kind][$item['id']] = $term->getKey();
            $this->report['created'][$group]++;
        }
    }

    /**
     * @param  list<array<string, mixed>>  $items
     */
    private function importForms(User $actor, array $items): void
    {
        foreach ($items as $item) {
            $this->context = 'Form “'.$item['name'].'”';

            // Overwriting pages must not add a copy of their form every time.
            $existing = $this->conflicts === self::OVERWRITE
                ? Form::query()->where('name', $item['name'])->where('kind', $item['kind'])->orderBy('id')->value('id')
                : null;

            if ($existing !== null) {
                $this->map['form'][$item['id']] = (int) $existing;
                $this->report['reused']['forms']++;

                continue;
            }

            $this->attempt(function () use ($actor, $item): void {
                $form = new Form([
                    'name' => $item['name'],
                    'kind' => $item['kind'],
                    'fields' => FormFields::validate($item['fields'], $item['kind']),
                    'submit_label' => $item['submit_label'] ?? null,
                    'success_message' => $item['success_message'] ?? null,
                    'is_enabled' => (bool) ($item['is_enabled'] ?? true),
                    'use_captcha' => (bool) ($item['use_captcha'] ?? false),
                    'retention_days' => $item['retention_days'] ?? null,
                    // Notification addresses never travel with an export.
                    'notify_emails' => [$actor->email],
                ]);
                $form->forceFill(['created_by' => $actor->getKey()])->save();
                $this->map['form'][$item['id']] = $form->getKey();
                $this->report['created']['forms']++;
            });
        }
    }

    /**
     * @param  list<array{name: string, theme: array<string, mixed>}>  $items
     */
    private function importPresets(User $actor, array $items): void
    {
        $taken = array_map('strtolower', [...ThemePresets::names(), ...ThemePreset::query()->pluck('name')->all()]);

        foreach ($items as $item) {
            if (in_array(strtolower($item['name']), $taken, true)) {
                continue;
            }

            $this->context = 'Theme preset “'.$item['name'].'”';
            $this->attempt(function () use ($actor, $item): void {
                $this->presets->save($actor, $item['name'], $item['theme']);
                $this->report['created']['theme_presets']++;
            });
        }
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @param  list<callable(): void>  $later
     */
    private function importSections(User $actor, array $items, array &$later): void
    {
        $created = [];
        $replaced = [];

        // Every section exists before any is filled, so sections can hold each other.
        foreach ($items as $item) {
            $this->context = 'Reusable section “'.$item['name'].'”';
            $existing = $this->conflicts === self::OVERWRITE
                ? ReusableSection::query()->where('name', $item['name'])->orderBy('id')->first()
                : null;

            if ($existing !== null) {
                $this->map['section'][$item['id']] = $existing->getKey();
                unset($this->pending['section'][$item['id']]);
                $created[] = [$existing, $item];
                $replaced[$existing->getKey()] = true;

                continue;
            }

            $this->attempt(function () use ($actor, $item, &$created): void {
                $section = $this->sections->create($actor, $item['name'], [], $item['description'] ?? null);
                $this->map['section'][$item['id']] = $section->getKey();
                unset($this->pending['section'][$item['id']]);
                $created[] = [$section, $item];
                $this->report['created']['sections']++;
            });
        }

        // Filled once posts exist too, since a section may list posts.
        $later[] = function () use ($actor, &$created, &$replaced): void {
            foreach ($created as [$section, $item]) {
                $this->context = 'Reusable section “'.$item['name'].'”';
                $this->attempt(function () use ($actor, $section, $item, $replaced): void {
                    $section = $section->fresh() ?? $section;
                    $before = [$section->draft_version_id, $section->published_version_id];

                    if (($item['published'] ?? null) !== null) {
                        $section = $this->sections->saveDraft($actor, $section, $item['name'], $this->references($item['published']), $section->lock_version, $item['description'] ?? null);
                        $section = $this->sections->publish($actor, $section, $section->lock_version);
                    }

                    if (($item['draft'] ?? null) !== null) {
                        $section = $this->sections->saveDraft($actor, $section, $item['name'], $this->references($item['draft']), $section->lock_version, $item['description'] ?? null);
                    }

                    if (isset($replaced[$section->getKey()])) {
                        $same = $before === [$section->draft_version_id, $section->published_version_id];
                        $this->report[$same ? 'unchanged' : 'updated'][] = 'Reusable section “'.$item['name'].'”';
                    }
                });
            }
        };
    }

    /**
     * App roles are matched by key, like the rules that speak of them. One
     * that is here already stays as it is unless overwriting. Nobody gets a
     * role from a file.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function importRoles(array $items): void
    {
        foreach ($items as $item) {
            $this->context = 'App role “'.$item['name'].'”';
            $role = AppRole::withTrashed()->where('key', $item['key'])->first();
            $attributes = ['name' => $item['name'], 'description' => $item['description'] ?? null, 'joinable' => (bool) $item['joinable']];

            if ($role === null) {
                AppRole::query()->make($attributes)->forceFill(['key' => $item['key']])->save();
                $this->report['created']['app_roles']++;
            } elseif ($role->trashed()) {
                // Deleted here, and nobody has had it since.
                $role->fill($attributes)->restore();
                $this->report['created']['app_roles']++;
            } elseif ($this->conflicts !== self::OVERWRITE) {
                $this->report['reused']['app_roles']++;
            } else {
                if (! $role->joinable && $attributes['joinable']) {
                    $this->warn('Only staff gave it here. Members can now take it themselves, as in the file.');
                }

                $role->fill($attributes);
                $this->report[$role->isDirty() ? 'updated' : 'unchanged'][] = 'App role “'.$item['name'].'”';
                $role->save();
            }
        }
    }

    /**
     * Automations arrive switched off, for somebody to look at first. One
     * that is here already stays as it is unless overwriting.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function importAutomations(User $actor, array $items): void
    {
        $automations = app(Automations::class);

        foreach ($items as $item) {
            $this->context = 'Automation “'.$item['name'].'”';
            $existing = Automation::query()->with(['collection.schema', 'version'])->where('key', $item['key'])->first();
            $collection = ContentCollection::query()->with('schema')->where('key', $item['collection'])->first();

            if ($existing !== null && $this->conflicts !== self::OVERWRITE) {
                $this->report['reused']['automations']++;

                continue;
            }

            if ($collection === null || ($existing !== null && ! $existing->collection->is($collection))) {
                $this->warn('It was left out: its collection is not here.');

                continue;
            }

            if (! Gate::forUser($actor)->allows('create', Automation::class)) {
                $this->warn('It was left out: you do not have permission to manage automations.');

                continue;
            }

            $toStaff = false;
            $actions = array_map(function (array $action) use ($actor, &$toStaff): array {
                if (is_array($action['to'] ?? null)) {
                    $toStaff = $toStaff || in_array('staff', $action['to'], true);
                    $action['to'] = array_map(fn (mixed $person) => $person === 'staff' ? "staff:{$actor->getKey()}" : $person, $action['to']);
                    $slug = $action['page'] ?? null;
                    $action['page_id'] = is_string($slug) ? $this->itemAt(Page::class, $slug) : null;
                    unset($action['page']);
                }

                return $action;
            }, $item['definition']['actions']);

            try {
                $definition = ['actions' => $actions] + $item['definition'];
                // Alone, so one that does not work here does not undo the rest.
                DB::transaction(function () use ($actor, $automations, $existing, $collection, $item, $definition): void {
                    if ($existing === null) {
                        $automations->create($actor, $item['name'], $collection, $definition, $item['key']);
                        $this->report['created']['automations']++;

                        return;
                    }

                    $before = [$existing->active_version_id, $existing->name];
                    $automations->update($actor, $existing, $item['name'], $definition);

                    if ($before[0] !== $existing->active_version_id) {
                        $automations->switchOff($actor, $existing);
                    }

                    $this->report[$before === [$existing->active_version_id, $existing->name] ? 'unchanged' : 'updated'][] = 'Automation “'.$item['name'].'”';
                });

                if ($toStaff) {
                    $this->warn('It sends email to staff. Accounts are not in the file, so for now that is you.');
                }
            } catch (ValidationException $e) {
                $this->warn('It was left out: '.$e->validator->errors()->first());
            }
        }

        if ($this->report['created']['automations'] > 0) {
            $this->context = null;
            $this->warn('Automations are switched off until you switch them on, under Apps › Automations.');
        }
    }

    /**
     * Collections are matched by key. One that is here already keeps its
     * name, address, fields and access rules unless overwriting; either way
     * entries only bring values for fields it has.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function importCollections(User $actor, array $items): void
    {
        // A collection comes after the ones it links to. Where they link to each
        // other, it starts without those fields and gets them at the end.
        $unfinished = [];

        while ($items !== []) {
            $here = ContentCollection::query()->pluck('key')->all();
            $missing = fn (array $item): array => array_diff(array_filter(array_column($item['fields'], 'target')), $here);
            $next = array_key_first(array_filter($items, fn (array $item) => $missing($item) === [])) ?? array_key_first($items);
            $item = $items[$next];
            unset($items[$next]);

            if ($this->importCollection($actor, $item, $missing($item)) && $missing($item) !== []) {
                $unfinished[] = $item;
            }
        }

        foreach ($unfinished as $item) {
            $this->context = 'Collection “'.$item['name'].'”';
            $this->attempt(function () use ($actor, $item): void {
                $collection = ContentCollection::query()->with('schema')->findOrFail($this->map['collection'][$item['id']]);
                app(Collections::class)->update($actor, $collection, ['path' => $collection->path] + $this->collectionData($item));
            });
        }
    }

    /**
     * @param  array<string, mixed>  $item
     * @param  array<string>  $missing  Keys of collections it links to that do not exist yet.
     * @return bool Whether it now has what is in the file.
     */
    private function importCollection(User $actor, array $item, array $missing): bool
    {
        $collections = app(Collections::class);
        $this->context = 'Collection “'.$item['name'].'”';
        $existing = ContentCollection::query()->with('schema')->where('key', $item['key'])->first();

        if ($existing !== null && $existing->kind !== ($item['kind'] ?? ContentCollection::KIND_CONTENT)) {
            $this->warn('Another kind of collection here has the same key, “'.$item['key'].'”. It was left as it is.');

            return false;
        }

        if ($existing !== null && $this->conflicts !== self::OVERWRITE) {
            $this->map['collection'][$item['id']] = $existing->getKey();
            $this->report['reused']['collections']++;

            if (array_diff(array_column($item['fields'], 'key'), array_column($existing->fields(), 'key')) !== []) {
                $this->warn('It is here already, without some of the fields in the file. What is in those was left out.');
            }

            return false;
        }

        $done = false;

        $this->attempt(function () use ($actor, $item, $missing, $existing, $collections, &$done): void {
            $data = $this->collectionData($item);

            if ($missing !== []) {
                // Rules may speak of the fields left out, so they wait too.
                $data['fields'] = array_map(
                    fn (array $field) => ['see' => [], 'change' => []] + $field,
                    array_values(array_filter($data['fields'], fn (array $field) => ! in_array($field['target'] ?? null, $missing, true))),
                );
                unset($data['app']);
            }

            if ($data['path'] !== null && ContentCollection::query()->where('path', $data['path'])->when($existing, fn ($q) => $q->whereKeyNot($existing->getKey()))->exists()) {
                $data['path'] = $existing?->path;
                $this->warn('Another collection here has its address, /'.$item['path'].'. Choose one for it under Collections.');
            }

            $before = $existing === null ? null : [$existing->active_schema_id, $existing->app()];

            if ($existing !== null && $missing !== []) {
                // Everything at once at the end, so what it has is not taken away in between.
                $collection = $existing;
            } else {
                $collection = $existing === null ? $collections->create($actor, $data) : $collections->update($actor, $existing, $data);
            }

            $layout = $this->map['section'][$item['layout_section_id'] ?? 0] ?? null;

            if ($layout !== null) {
                $collection->forceFill(['layout_section_id' => $layout])->save();
            }

            $this->map['collection'][$item['id']] = $collection->getKey();
            $done = true;

            if ($before === null) {
                $this->report['created']['collections']++;

                return;
            }

            if ($before[1]['access'] != $collection->app()['access']) {
                $this->warn('Who can see and change what is in it now follows the file.');
            }

            $this->report[$missing === [] && $before === [$collection->active_schema_id, $collection->app()] ? 'unchanged' : 'updated'][] = 'Collection “'.$item['name'].'”';
        });

        return $done;
    }

    /**
     * @param  array<string, mixed>  $item
     * @return array<string, mixed>
     */
    private function collectionData(array $item): array
    {
        return array_intersect_key($item, array_flip(['key', 'kind', 'name', 'singular', 'description', 'path', 'fields', 'app']));
    }

    /**
     * Entries after the ones they cannot do without. Links that may be empty
     * are filled in at the end, like any content that comes too early.
     *
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function linkedFirst(array $items): array
    {
        $waiting = array_column($items, null, 'id');
        $ordered = [];
        $required = ContentCollection::query()->with('schema')->whereKey(array_filter($this->map['collection']))->get()->mapWithKeys(fn (ContentCollection $collection) => [
            $collection->getKey() => array_column(array_filter($collection->fields(), fn (array $field) => $field['required'] && $field['target'] !== null), 'key', 'key'),
        ]);

        $place = function (array $item) use (&$place, &$waiting, &$ordered, $required): void {
            unset($waiting[$item['id']]);
            $needs = $required[$this->map['collection'][$item['collection_id']] ?? 0] ?? [];

            foreach (['published', 'draft'] as $which) {
                foreach (array_intersect_key((array) ($item[$which]['values'] ?? []), $needs) as $value) {
                    foreach (is_array($value) ? (array) ($value['entry_ids'] ?? []) : [] as $id) {
                        if (is_int($id) && isset($waiting[$id])) {
                            $place($waiting[$id]);
                        }
                    }
                }
            }

            $ordered[] = $item;
        };

        foreach ($items as $item) {
            if (isset($waiting[$item['id']])) {
                $place($item);
            }
        }

        return $ordered;
    }

    /**
     * An entry from the file as ContentDraftService takes it: pictures,
     * files and links back to plain IDs, and only fields its collection has here.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function entryInput(array $input): array
    {
        $fields = ContentCollection::query()->with('schema')->find($input['collection_id'] ?? null)?->fields() ?? [];
        $values = array_intersect_key((array) ($input['values'] ?? []), array_flip(array_column($fields, 'key')));

        $input['values'] = array_map(fn ($value) => match (true) {
            is_array($value) && array_key_exists('media_id', $value) => $value['media_id'],
            is_array($value) && array_key_exists('entry_ids', $value) => $value['entry_ids'],
            default => $value,
        }, $values);

        return $input;
    }

    private function label(string $kind, ?int $collection): string
    {
        return match ($kind) {
            'page' => 'Page',
            'post' => 'Post',
            default => (string) (ContentCollection::query()->whereKey($collection)->value('singular') ?? 'Entry'),
        };
    }

    private function address(string $kind, string $slug, ?int $collection): string
    {
        return match ($kind) {
            'page' => '/'.$slug,
            'post' => '/blog/'.$slug,
            default => ($path = ContentCollection::query()->find($collection)?->entryPath($slug)) === null ? $slug : '/'.$path,
        };
    }

    /**
     * Decide every page's and post's address before creating any, so the
     * report is complete and links can be checked.
     *
     * @param  array<string, mixed>  $content
     * @return array<string, array<int, string|null>> kind => old ID => new slug (null: skipped)
     */
    private function settleSlugs(array $content, string $conflicts): array
    {
        $slugs = ['post' => [], 'page' => [], 'entry' => []];

        foreach (self::ITEMS as $group => $class) {
            $kind = $class::contentType();
            $usedIn = [];

            foreach ($content[$group] ?? [] as $item) {
                $snapshot = $item['published'] ?? $item['draft'] ?? null;
                $slug = $snapshot['slug'];
                // An entry's address only has to be free within its collection.
                $within = $kind === 'entry' ? ($this->map['collection'][$item['collection_id']] ?? null) : null;

                if ($kind === 'entry' && $within === null) {
                    $slugs[$kind][$item['id']] = null;
                    unset($this->pending[$kind][$item['id']]);
                    $this->report['skipped'][] = 'Entry “'.$snapshot['title'].'”: its collection was not imported.';

                    continue;
                }

                $used = &$usedIn[$within ?? 0];
                $used ??= [];
                $label = $this->label($kind, $within).' “'.$snapshot['title'].'” ('.$this->address($kind, $slug, $within).')';

                if ($conflicts === self::OVERWRITE && ! isset($used[$slug]) && $this->slugTaken($class, $slug, $within)) {
                    $existing = $this->itemAt($class, $slug, $within);
                    unset($this->pending[$kind][$item['id']]);

                    if ($existing === null) {
                        // In the trash here, where somebody put it on purpose.
                        $slugs[$kind][$item['id']] = null;
                        $this->report['skipped'][] = $label.': the one with this address is in the trash. Restore it first to replace it.';

                        continue;
                    }

                    if (! in_array($existing, $this->replaces[$kind], true)) {
                        $this->map[$kind][$item['id']] = $existing;
                        $this->replaces[$kind][$item['id']] = $existing;
                        $slugs[$kind][$item['id']] = $slug;
                        $used[$slug] = true;

                        continue;
                    }
                }

                if ($this->slugTaken($class, $slug, $within) || isset($used[$slug])) {
                    if ($conflicts === self::SKIP) {
                        $slugs[$kind][$item['id']] = null;
                        $this->report['skipped'][] = $label;
                        $existing = $class::slugPeers(['collection_id' => $within])->where(fn ($q) => $q->where('published_slug', $slug)->orWhere('draft_slug', $slug))->value('id');

                        if ($existing !== null) {
                            $this->map[$kind][$item['id']] = (int) $existing;
                        }

                        unset($this->pending[$kind][$item['id']]);

                        continue;
                    }

                    $free = $this->freeSlug($class, $slug, $used, $within);
                    $this->report['renamed'][$this->address($kind, $slug, $within)] = $this->address($kind, $free, $within);
                    $slug = $free;
                }

                $used[$slug] = true;
                $slugs[$kind][$item['id']] = $slug;
            }

            unset($used);
        }

        return $slugs;
    }

    /**
     * @param  class-string<VersionedModel>  $class
     * @param  array<string, mixed>  $item
     * @param  array<string, array<int, string|null>>  $slugs
     * @param  list<callable(): void>  $later
     */
    private function importItem(User $actor, string $class, string $group, array $item, array $slugs, array &$later): void
    {
        $kind = $class::contentType();
        $slug = $slugs[$kind][$item['id']] ?? null;

        if ($slug === null) {
            return;
        }

        $snapshot = $item['published'] ?? $item['draft'] ?? null;
        $label = $this->label($kind, $kind === 'entry' ? ($this->map['collection'][$item['collection_id']] ?? null) : null).' “'.$snapshot['title'].'”';

        if (isset($this->replaces[$kind][$item['id']])) {
            // Last, so everything new it points at exists.
            $later[] = function () use ($actor, $class, $kind, $item, $slug, $label): void {
                $this->context = $label;
                $this->attempt(fn () => $this->replaceItem($actor, $class::query()->findOrFail($this->replaces[$kind][$item['id']]), $item, $slug, $label));
            };

            return;
        }

        $this->context = $label;

        $prepare = function (array $snapshot) use ($actor, $slug, $kind): array {
            $input = [...$this->references($snapshot), 'slug' => $slug];

            if ($kind === 'entry') {
                $input = $this->entryInput($input);
            }

            if ($kind === 'post') {
                $input['author_id'] = $actor->getKey();
            }

            // Passwords never travel with an export.
            if (($input['visibility'] ?? null) === ContentVisibility::Password->value) {
                $input['visibility'] = ContentVisibility::Private->value;
                $this->warn('It was password-protected and is now private. Set a new password to share it again.');
            }

            return $input;
        };

        $needsLater = $this->hasPendingReferences($item['published'] ?? null) || $this->hasPendingReferences($item['draft'] ?? null);

        $this->attempt(function () use ($actor, $class, $group, $item, $snapshot, $prepare, $needsLater, $kind, $label, &$later): void {
            if ($needsLater && $kind === 'entry') {
                // Links between entries wait as well.
                $snapshot['values'] = array_filter((array) ($snapshot['values'] ?? []), fn ($value) => ! is_array($value) || ! array_key_exists('entry_ids', $value));
            }

            $first = $prepare($snapshot);

            if ($needsLater) {
                $first['blocks'] = [];
            }

            $content = $this->drafts->create($actor, $class, $first, 'Imported');
            $this->map[$kind][$item['id']] = $content->getKey();

            if ($content instanceof Post) {
                $this->createdPosts[$item['id']] = $content->getKey();

                if (array_key_exists('comments_enabled', $item)) {
                    $content->forceFill(['comments_enabled' => (bool) $item['comments_enabled']])->saveQuietly();
                }
            }
            unset($this->pending[$kind][$item['id']]);
            $this->report['created'][$group]++;

            $finish = function () use ($actor, $content, $item, $prepare, $needsLater): void {
                $content = $content->fresh() ?? $content;

                if ($needsLater) {
                    $this->drafts->saveDraft($actor, $content, $prepare($item['published'] ?? $item['draft'] ?? null), $content->lock_version, 'Imported');
                    $content = $content->fresh() ?? $content;
                }

                if (($item['published'] ?? null) !== null) {
                    $this->publisher->publish($actor, $content);
                    $content = $content->fresh() ?? $content;

                    if (($item['draft'] ?? null) !== null) {
                        $this->drafts->saveDraft($actor, $content, $prepare($item['draft']), $content->lock_version, 'Imported draft');
                        $content = $content->fresh() ?? $content;
                    }
                }

                if ($item['archived'] ?? false) {
                    $this->publisher->archive($actor, $content);
                }
            };

            if ($needsLater) {
                $later[] = function () use ($finish, $label): void {
                    $this->context = $label;
                    $this->attempt($finish);
                };
            } else {
                $finish();
            }
        });
    }

    /**
     * Put an imported page or post in the one here with the same address, as
     * a new version. The content it had stays in its history. What was live
     * stays live, even when the file holds only a draft of it.
     *
     * @param  array<string, mixed>  $item
     */
    private function replaceItem(User $actor, VersionedModel $content, array $item, string $slug, string $label): void
    {
        $changed = false;

        foreach (['published', 'draft'] as $which) {
            if (! is_array($item[$which] ?? null)) {
                continue;
            }

            $current = $which === 'published' && $content->isLive() ? $content->publishedVersion : $content->draftVersion;
            $input = [...$this->keepPlans($item[$which], $this->references($item[$which]), $current === null ? [] : $current->content), 'slug' => $slug];

            if ($content instanceof Entry) {
                $input = $this->entryInput($input);
            }

            if ($content instanceof Post) {
                $author = $current?->get('author_id');
                $input['author_id'] = User::query()->whereKey($author)->exists() ? $author : $actor->getKey();
            }

            if (($input['visibility'] ?? null) === ContentVisibility::Password->value
                && ($content->draftVersion?->get('visibility') !== ContentVisibility::Password->value || blank($content->draftVersion->get('password_hash')))) {
                $input['visibility'] = ContentVisibility::Private->value;
                $this->warn('It is password-protected in the file, and passwords are never exported. It is now private: set a password to share it again.');
            }

            $isPublic = ($input['visibility'] ?? ContentVisibility::Public->value) === ContentVisibility::Public->value;

            if ($which === 'published' && $isPublic && $content->isLive() && $content->published_visibility !== ContentVisibility::Public) {
                $this->warn('It was not open to everyone here, and is public now, as in the file.');
            }

            if (($which === 'draft' || $content->isLive()) && $current !== null && $this->sameContent($actor, $content, $input, $current->content)) {
                continue;
            }

            $this->drafts->saveDraft($actor, $content, $input, $content->lock_version, $which === 'published' ? 'Replaced by an import' : 'Draft replaced by an import');
            $content = $content->fresh() ?? $content;

            if ($which === 'published') {
                $this->publisher->publish($actor, $content);
                $content = $content->fresh() ?? $content;
            }

            $changed = true;
        }

        if (($item['archived'] ?? false) && $content->isLive()) {
            $this->warn('It is archived in the file. Here it stays live: archive it yourself if you want that.');
        }

        $this->report[$changed ? 'updated' : 'unchanged'][] = $label.' ('.(ContentLinks::path($content, $slug) ?? $slug).')';
    }

    /**
     * Whether saving this input would leave the content as it is. Block IDs
     * do not count: they differ between websites.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $current
     */
    private function sameContent(User $actor, VersionedModel $content, array $input, array $current): bool
    {
        $new = $this->validator->validate($content::class, $input, $content, $content->draftVersion?->content, $actor);

        return $this->comparable($new) === $this->comparable($this->drafts->inputFromSnapshot($current));
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function comparable(array $data): array
    {
        unset($data['password_hash'], $data['reading_time_minutes'], $data['fields_version']);

        if (isset($data['type'], $data['data'])) {
            unset($data['id']);
        }

        if (! array_is_list($data)) {
            ksort($data);
        }

        return array_map(fn ($value) => is_array($value) ? $this->comparable($value) : $value, $data);
    }

    /**
     * Plans have other IDs on every website, so pricing tables keep the plans
     * chosen here: first table to first table, while there are as many.
     *
     * @param  array<array-key, mixed>  $imported  as in the file
     * @param  array<array-key, mixed>  $input
     * @param  array<array-key, mixed>  $current
     * @return array<array-key, mixed>
     */
    private function keepPlans(array $imported, array $input, array $current): array
    {
        $chosen = $this->planChoices($current);

        if (count($chosen) !== count($this->planChoices($imported))) {
            if (array_filter([...$chosen, ...$this->planChoices($imported)]) !== []) {
                $this->warn('Choose the plans its pricing tables show: which ones is not exported, so they show all of them.');
            }

            return $input;
        }

        $fill = function (array $data) use (&$fill, &$chosen): array {
            foreach ($data as $key => $value) {
                if ($key === 'plan_ids') {
                    $data[$key] = array_shift($chosen);
                } elseif (is_array($value)) {
                    $data[$key] = $fill($value);
                }
            }

            return $data;
        };

        return $fill($input);
    }

    /**
     * @param  array<array-key, mixed>  $data
     * @return list<mixed>
     */
    private function planChoices(array $data): array
    {
        $choices = [];

        foreach ($data as $key => $value) {
            if ($key === 'plan_ids') {
                $choices[] = $value;
            } elseif (is_array($value)) {
                array_push($choices, ...$this->planChoices($value));
            }
        }

        return $choices;
    }

    /**
     * Comments on the imported posts, in their threads. Comments on posts
     * that were left out or kept as they were are skipped; a reply whose
     * comment did not come along becomes a comment of its own.
     *
     * @param  list<array<string, mixed>>  $items
     */
    private function importComments(array $items): void
    {
        $this->context = null;
        $comments = app(Comments::class);
        $map = [];

        foreach ($items as $item) {
            // Only posts this import created: a kept post already has its own comments.
            $postId = $this->createdPosts[$item['post_id']] ?? null;

            if ($postId === null) {
                continue;
            }

            $this->attempt(function () use ($item, $postId, $comments, &$map): void {
                $parent = $map[$item['parent_id'] ?? 0] ?? null;
                $created = isset($item['created_at']) ? Carbon::parse((string) $item['created_at']) : now();
                $status = CommentStatus::from((string) $item['status']);

                $comment = new Comment;
                $comment->forceFill([
                    'post_id' => $postId,
                    'parent_id' => $parent,
                    'author_name' => Str::limit(trim((string) $item['author_name']), 80, ''),
                    'body' => $comments->clean((string) $item['body']),
                    'status' => $status,
                    'approved_at' => $status === CommentStatus::Approved ? $created : null,
                    'created_at' => $created,
                    'updated_at' => $created,
                ])->save();

                $map[$item['id']] = $comment->getKey();
                $this->report['created']['comments']++;
            });
        }
    }

    /**
     * @param  array<string, mixed>  $design
     */
    private function importDesign(User $actor, array $design, bool $withCss): void
    {
        $this->context = 'Design';

        $this->attempt(function () use ($actor, $design, $withCss): void {
            // Custom CSS is the site owner's own work, so an import replaces it
            // only when asked, and never the admin part, which is shown to
            // every member of staff.
            $css = $this->design->draft()['custom_css'];
            $ignoredCss = false;

            foreach (['published', 'draft'] as $which) {
                if (! is_array($design[$which] ?? null)) {
                    continue;
                }

                $document = DesignDocument::hydrate($design[$which]);
                $website = $withCss ? ($document['custom_css']['website'] ?? null) : $css['website'];
                $ignoredCss = $ignoredCss || (! $withCss && $document['custom_css'] != $css);
                $document['custom_css'] = [...$css, 'website' => $website];

                foreach ($document['menus'] as $m => $menu) {
                    $document['menus'][$m]['items'] = $this->menuItems($menu['items']);
                }

                $this->design->saveDraft($actor, $document, $this->design->state()->lock_version, 'imported');

                if ($which === 'published') {
                    $this->design->publish($actor, $this->design->state()->lock_version);
                }
            }

            if ($ignoredCss) {
                $this->warn('Custom CSS in the file was not imported: this site keeps its own.');
            }
        });
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function menuItems(array $items): array
    {
        $kinds = ['page' => 'page', 'post' => 'post', 'category' => 'category', 'anchor' => 'page'];
        $result = [];

        foreach ($items as $item) {
            $kind = $kinds[$item['type']] ?? null;

            if ($kind !== null && $item['target'] !== null) {
                $item['target'] = $this->map[$kind][$item['target']] ?? null;

                if ($item['target'] === null && $item['type'] !== 'anchor') {
                    $this->warn('The menu link “'.($item['label'] ?? $item['type']).'” was left out: what it pointed to was not imported.');

                    continue;
                }
            }

            if (isset($item['children'])) {
                $item['children'] = $this->menuItems($item['children']);
            }

            $result[] = $item;
        }

        return $result;
    }

    /**
     * Only whitelisted settings are imported, and each is checked against
     * its own rule here: the type and value in the file are never trusted
     * as they are.
     *
     * @param  array<string, array{value: string|null, type: string}>  $settings
     */
    private function importSettings(array $settings): void
    {
        $this->context = 'Settings';

        foreach ($settings as $key => $setting) {
            if (! in_array($key, ExportFormat::SETTINGS, true)) {
                continue;
            }

            $value = trim((string) ($setting['value'] ?? ''));
            $type = in_array($key, ExportFormat::BOOLEAN_SETTINGS, true) ? 'boolean' : 'string';

            if (in_array($key, ExportFormat::PAGE_SETTINGS, true)) {
                $value = $value === '' ? '' : (string) ($this->map['page'][(int) $value] ?? '');

                if ($value === '' && filled($setting['value'])) {
                    $this->warn("{$key} was not imported: its page was not imported.");

                    continue;
                }
            } elseif (! $this->validSetting($key, $value)) {
                $this->warn("{$key} was not imported: its value is not one this site accepts.");

                continue;
            }

            if ($key === AnalyticsIntegrations::CONSENT_REQUIRED && $value === 'false'
                && Setting::getBooleanValue($key, true)) {
                $this->warn('This import turns off the request for consent before analytics load. Check Site Settings › Privacy.');
            }

            Setting::query()->updateOrCreate(
                ['key' => $key],
                ['value' => $value, 'type' => $type, 'group' => Str::before($key, '.')],
            );
        }
    }

    private function validSetting(string $key, string $value): bool
    {
        return match (true) {
            in_array($key, ExportFormat::BOOLEAN_SETTINGS, true) => in_array($value, ['true', 'false'], true),
            $key === 'site.name' => $value !== '' && mb_strlen($value) <= 255,
            $key === 'site.description' => mb_strlen($value) <= 255,
            $key === 'site.timezone' => in_array($value, DateTimeZone::listIdentifiers(), true),
            $key === 'site.language' => SiteLanguages::supports($value),
            $key === AnalyticsIntegrations::BANNER_TEXT => mb_strlen($value) <= 300,
            default => false,
        };
    }

    // ---------------------------------------------------------------------
    // References
    // ---------------------------------------------------------------------

    /**
     * Point every ID in imported content at the new records. A reference
     * to something not imported is dropped (and validation then says
     * whether the content still makes sense without it).
     *
     * @param  array<array-key, mixed>  $data
     * @return array<array-key, mixed>
     */
    private function references(array $data): array
    {
        foreach ($data as $key => $value) {
            $kind = is_string($key) ? (ExportFormat::REFERENCE_KEYS[$key] ?? null) : null;

            if ($kind === 'plan') {
                // Plans belong to this server's billing setup; a table with none chosen shows all.
                $data[$key] = [];
            } elseif ($kind !== null && is_array($value)) {
                $data[$key] = array_values(array_filter(array_map(fn ($id) => is_int($id) ? ($this->map[$kind][$id] ?? null) : null, $value)));

                if ($this->conflicts === self::OVERWRITE && count($data[$key]) < count($value)) {
                    $this->warn("A link to a {$kind} that is not on this website was removed.");
                }
            } elseif ($kind !== null && is_int($value)) {
                $data[$key] = $this->map[$kind][$value] ?? null;

                if ($data[$key] === null) {
                    $this->warn("A link to a {$kind} that was not imported was removed.");
                }
            } elseif (is_array($value)) {
                $data[$key] = $this->references($value);
            }
        }

        return $data;
    }

    /**
     * @param  array<array-key, mixed>|null  $data
     */
    private function hasPendingReferences(?array $data): bool
    {
        if ($data === null) {
            return false;
        }

        foreach ($data as $key => $value) {
            $kind = is_string($key) ? (ExportFormat::REFERENCE_KEYS[$key] ?? null) : null;

            if ($kind !== null && $kind !== 'plan') {
                foreach ((array) $value as $id) {
                    if (is_int($id) && isset($this->pending[$kind][$id])) {
                        return true;
                    }
                }
            } elseif (is_array($value) && $this->hasPendingReferences($value)) {
                return true;
            }
        }

        return false;
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /**
     * Run one step, recording a validation failure against the item
     * instead of stopping, so one import reports every problem at once.
     */
    private function attempt(callable $step): void
    {
        try {
            DB::transaction(fn () => $step());
        } catch (ValidationException $e) {
            foreach (array_slice($e->validator->errors()->all(), 0, 3) as $message) {
                $this->report['errors'][] = ($this->context ?? 'Import').': '.$message;
            }
        } catch (\TypeError|\ValueError) {
            // Data of the wrong shape (hand-edited or damaged export).
            $this->report['errors'][] = ($this->context ?? 'Import').': the data is not in the expected format.';
        }
    }

    private function warn(string $message): void
    {
        $line = ($this->context ?? 'Import').': '.$message;

        if (! in_array($line, $this->report['warnings'], true) && count($this->report['warnings']) < 200) {
            $this->report['warnings'][] = $line;
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cleanSeo(mixed $seo): ?array
    {
        if (! is_array($seo)) {
            return null;
        }

        return array_filter(
            array_intersect_key($seo, array_flip(['title', 'description'])),
            fn ($value) => is_string($value) && mb_strlen($value) <= 500,
        );
    }

    /**
     * @param  class-string<VersionedModel>  $class
     */
    private function slugTaken(string $class, string $slug, ?int $within = null): bool
    {
        return $class::slugPeers(['collection_id' => $within])->withTrashed()
            ->where(fn ($q) => $q->where('draft_slug', $slug)->orWhere('published_slug', $slug))
            ->exists();
    }

    /**
     * The page, post or entry at an address, the live one first. Null when only one in the trash has it.
     *
     * @param  class-string<VersionedModel>  $class
     */
    private function itemAt(string $class, string $slug, ?int $within = null): ?int
    {
        $peers = ['collection_id' => $within];

        return $class::slugPeers($peers)->where('published_slug', $slug)->value('id')
            ?? $class::slugPeers($peers)->where('draft_slug', $slug)->orderBy('id')->value('id');
    }

    /**
     * @param  class-string<VersionedModel>  $class
     * @param  array<string, true>  $used
     */
    private function freeSlug(string $class, string $base, array $used, ?int $within = null): string
    {
        $suffix = 2;

        do {
            $slug = mb_substr($base, 0, 110)."-{$suffix}";
            $suffix++;
        } while ($this->slugTaken($class, $slug, $within) || isset($used[$slug]));

        return $slug;
    }

    /**
     * @param  list<Media>  $stored
     */
    private function deleteFiles(array $stored): void
    {
        foreach ($stored as $media) {
            Storage::disk($media->disk)->delete($media->filePaths());
        }
    }
}
