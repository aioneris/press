<?php

namespace App\Services\Content;

use App\Blocks\BlockRegistry;
use App\Filament\Resources\ContentCollectionResource;
use App\Filament\Resources\ReusableSectionResource;
use App\Models\ContentCollection;
use App\Models\ContentVersion;
use App\Models\ReusableSection;
use App\Models\User;
use App\Models\VersionedModel;
use App\Services\Audit\AuditLogger;
use App\Services\Content\Exceptions\ContentConflictException;
use App\Services\Media\MediaUploader;
use App\Services\Website\PublicCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

/**
 * Reusable sections: draft, publish, restore, duplicate and delete, with
 * usage tracking. Versions are content_versions rows, so media used in a
 * section is protected like media used in a page.
 *
 * Pages show a section's published version as it is now, so publishing a
 * section updates every page that uses it. A section cannot contain itself,
 * directly or through other sections, and a section shown on live content
 * cannot be deleted until it is detached there.
 */
class ReusableSections
{
    public const ABILITY = 'manage_sections';

    public const BLOCK_TYPE = 'reusable_section';

    /** Versions kept per section, besides the draft and live ones. */
    public const KEEP_VERSIONS = 30;

    public function __construct(
        private readonly BlockRegistry $blocks,
        private readonly ContentMediaReferences $mediaReferences,
        private readonly AuditLogger $audit,
    ) {}

    public function create(User $actor, string $name, array $blocks = [], ?string $description = null): ReusableSection
    {
        Gate::forUser($actor)->authorize(self::ABILITY);

        return DB::transaction(function () use ($actor, $name, $blocks, $description): ReusableSection {
            $section = new ReusableSection;
            $section->forceFill(['name' => $name, 'description' => $description, 'created_by' => $actor->getKey()])->save();

            $this->writeDraft($actor, $section, $blocks, 'Created');
            $this->audit->record('section.created', $actor, $section, ['name' => $name]);

            return $section->fresh(['draftVersion']) ?? $section;
        });
    }

    /**
     * Save new blocks (and name) as the draft. Nothing changes on the website.
     *
     * @param  array<int, mixed>  $blocks
     *
     * @throws ValidationException
     */
    public function saveDraft(User $actor, ReusableSection $section, string $name, array $blocks, int $lockVersion, ?string $description = null): ReusableSection
    {
        Gate::forUser($actor)->authorize(self::ABILITY);

        return DB::transaction(function () use ($actor, $section, $name, $blocks, $lockVersion, $description): ReusableSection {
            $section = $this->locked($section, $lockVersion);
            $section->forceFill(['name' => $name, 'description' => $description])->save();

            $normalized = $this->validate($section, $blocks);

            if ($section->draftVersion?->get('blocks') !== $normalized) {
                $this->writeDraft($actor, $section, $normalized, null, validated: true);
            }

            return $section->fresh(['draftVersion', 'publishedVersion']) ?? $section;
        });
    }

    /**
     * Put the draft live on every page that shows this section.
     */
    public function publish(User $actor, ReusableSection $section, int $lockVersion): ReusableSection
    {
        Gate::forUser($actor)->authorize(self::ABILITY);

        $section = DB::transaction(function () use ($actor, $section, $lockVersion): ReusableSection {
            $section = $this->locked($section, $lockVersion);
            $version = $section->draftVersion;

            if ($version === null || $version->getKey() === $section->published_version_id) {
                return $section;
            }

            // Checked again: another section may have changed since the draft was saved.
            $this->validate($section, (array) $version->get('blocks', []));

            $section->forceFill([
                'published_version_id' => $version->getKey(),
                'published_at' => now(),
                'published_by' => $actor->getKey(),
                'lock_version' => $section->lock_version + 1,
            ])->save();

            app(MediaUploader::class)->release(array_values(array_unique($this->mediaReferences->extract($version->content))));
            $this->audit->record('section.published', $actor, $section, ['version' => $version->version_number]);

            return $section;
        });

        app(PublicCache::class)->flush();

        return $section->fresh(['draftVersion', 'publishedVersion']) ?? $section;
    }

    /**
     * Take the section off the website: pages show nothing in its place.
     */
    public function unpublish(User $actor, ReusableSection $section): void
    {
        Gate::forUser($actor)->authorize(self::ABILITY);

        $section->forceFill(['published_version_id' => null, 'published_at' => null, 'lock_version' => $section->lock_version + 1])->save();
        $this->audit->record('section.unpublished', $actor, $section);
        app(PublicCache::class)->flush();
    }

    public function restore(User $actor, ReusableSection $section, ContentVersion $version, int $lockVersion): ReusableSection
    {
        abort_unless($version->versionable_type === ReusableSection::MORPH && $version->versionable_id === $section->getKey(), 404);

        return $this->saveDraft($actor, $section, $section->name, (array) $version->get('blocks', []), $lockVersion, $section->description);
    }

    public function duplicate(User $actor, ReusableSection $section): ReusableSection
    {
        $blocks = (array) ($section->draftVersion ?? $section->publishedVersion)?->get('blocks', []);

        return $this->create($actor, mb_substr('Copy of '.$section->name, 0, 120), $this->withoutIds($blocks), $section->description);
    }

    /**
     * @throws ValidationException When live content still shows the section.
     */
    public function delete(User $actor, ReusableSection $section): void
    {
        Gate::forUser($actor)->authorize(self::ABILITY);

        $live = array_filter($this->usage($section), fn (array $use) => $use['live']);

        if ($live !== []) {
            throw ValidationException::withMessages([
                'section' => 'This section is shown on '.implode(', ', array_column($live, 'title')).'. Detach it there first.',
            ]);
        }

        DB::transaction(function () use ($actor, $section): void {
            $this->audit->record('section.deleted', $actor, $section, ['name' => $section->name]);
            $section->forceFill(['draft_version_id' => null, 'published_version_id' => null])->save();
            ContentVersion::query()->where('versionable_type', ReusableSection::MORPH)->where('versionable_id', $section->getKey())->delete();
            $section->delete();
        });

        app(PublicCache::class)->flush();
    }

    /**
     * Where the section is used: pages, posts and other sections whose live
     * or draft version shows it.
     *
     * @return list<array{kind: string, title: string, live: bool, draft: bool, url: string|null}>
     */
    public function usage(ReusableSection $section): array
    {
        $id = $section->getKey();
        $usage = [];

        $versions = ContentVersion::query()
            // A quick text filter first (MySQL's JSON type and PostgreSQL's
            // jsonb write a space after the colon, SQLite does not); the exact
            // check is made on the decoded blocks below.
            ->where(function ($q) use ($id): void {
                foreach (['"section_id":', '"section_id": '] as $key) {
                    $q->orWhere('content', 'like', '%'.$key.$id.',%')->orWhere('content', 'like', '%'.$key.$id.'}%');
                }
            })
            ->get(['id', 'versionable_type', 'versionable_id', 'content']);

        foreach ($versions as $version) {
            if (! in_array($id, $this->referencedIds((array) $version->get('blocks', [])), true)) {
                continue;
            }

            $owner = $version->versionable;

            if ($owner instanceof VersionedModel) {
                $live = $owner->published_version_id === $version->getKey() && ! $owner->trashed() && $owner->archived_at === null;
                $draft = $owner->draft_version_id === $version->getKey();
                $kind = ContentLinks::kind($owner);
                $title = $owner->draft_title ?: 'Untitled';
                $url = ContentLinks::edit($owner);
            } elseif ($owner instanceof ReusableSection && $owner->getKey() !== $id) {
                $live = $owner->published_version_id === $version->getKey();
                $draft = $owner->draft_version_id === $version->getKey();
                $kind = 'Section';
                $title = $owner->name;
                $url = ReusableSectionResource::getUrl('edit', ['record' => $owner]);
            } else {
                continue;
            }

            if (! $live && ! $draft) {
                continue;
            }

            $key = $kind.':'.$owner->getKey();
            $usage[$key] = [
                'kind' => $kind,
                'title' => $title,
                'live' => $live || ($usage[$key]['live'] ?? false),
                'draft' => $draft || ($usage[$key]['draft'] ?? false),
                'url' => $url,
            ];
        }

        foreach (ContentCollection::query()->where('layout_section_id', $id)->get() as $collection) {
            $usage["Collection:{$collection->getKey()}"] = [
                'kind' => 'Collection',
                'title' => $collection->name,
                'live' => $section->isLive(),
                'draft' => true,
                'url' => ContentCollectionResource::getUrl('edit', ['record' => $collection]),
            ];
        }

        return array_values($usage);
    }

    /**
     * Section IDs that blocks show, including inside section columns.
     *
     * @param  array<int, mixed>  $blocks
     * @return list<int>
     */
    public function referencedIds(array $blocks): array
    {
        $ids = [];

        foreach ($blocks as $block) {
            if (! is_array($block)) {
                continue;
            }

            if (($block['type'] ?? null) === self::BLOCK_TYPE && is_int($block['data']['section_id'] ?? null)) {
                $ids[] = $block['data']['section_id'];
            }

            foreach ((array) ($block['data']['columns'] ?? []) as $column) {
                $ids = [...$ids, ...$this->referencedIds((array) ($column['blocks'] ?? []))];
            }
        }

        return array_values(array_unique($ids));
    }

    /**
     * Blocks to put in place of the section when detaching it: a copy of
     * its live (or else draft) blocks with fresh IDs.
     *
     * @return list<array<string, mixed>>
     */
    public function detachedBlocks(ReusableSection $section): array
    {
        return $this->withoutIds((array) ($section->publishedVersion ?? $section->draftVersion)?->get('blocks', []));
    }

    /**
     * @param  array<int, mixed>  $blocks
     * @return list<array<string, mixed>>
     *
     * @throws ValidationException
     */
    public function validate(?ReusableSection $section, array $blocks): array
    {
        $normalized = $this->blocks->validate($blocks);

        if ($section !== null && $this->reaches($this->referencedIds($normalized), $section->getKey())) {
            throw ValidationException::withMessages(['blocks' => 'A section cannot show itself, directly or through another section.']);
        }

        return $normalized;
    }

    /**
     * Whether following sections from these IDs leads back to the target.
     *
     * @param  list<int>  $ids
     */
    private function reaches(array $ids, int $target, array $seen = []): bool
    {
        foreach ($ids as $id) {
            if ($id === $target) {
                return true;
            }

            if (isset($seen[$id])) {
                continue;
            }

            $seen[$id] = true;
            $section = ReusableSection::query()->with(['draftVersion', 'publishedVersion'])->find($id);

            if ($section === null) {
                continue;
            }

            $next = array_values(array_unique([
                ...$this->referencedIds((array) $section->draftVersion?->get('blocks', [])),
                ...$this->referencedIds((array) $section->publishedVersion?->get('blocks', [])),
            ]));

            if ($this->reaches($next, $target, $seen)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<int, mixed>  $blocks
     */
    private function writeDraft(User $actor, ReusableSection $section, array $blocks, ?string $description, bool $validated = false): ContentVersion
    {
        $blocks = $validated ? $blocks : $this->validate($section, $blocks);

        $version = ContentVersion::query()->create([
            'versionable_type' => ReusableSection::MORPH,
            'versionable_id' => $section->getKey(),
            'version_number' => (int) $section->versions()->max('version_number') + 1,
            'schema_version' => ContentVersion::SCHEMA_VERSION,
            'content' => ['title' => $section->name, 'blocks' => $blocks],
            'change_description' => $description,
            'created_by' => $actor->getKey(),
        ]);

        $this->mediaReferences->record($version);

        $section->forceFill(['draft_version_id' => $version->getKey(), 'lock_version' => $section->lock_version + 1])->save();
        $this->prune($section);

        return $version;
    }

    private function prune(ReusableSection $section): void
    {
        $old = ContentVersion::query()
            ->where('versionable_type', ReusableSection::MORPH)
            ->where('versionable_id', $section->getKey())
            ->whereNotIn('id', array_filter([$section->draft_version_id, $section->published_version_id]))
            ->orderByDesc('version_number')
            ->offset(self::KEEP_VERSIONS)
            ->limit(500) // Pruned on every write, so only a few are ever past the cap.
            ->pluck('id');

        if ($old->isNotEmpty()) {
            ContentVersion::query()->whereIn('restored_from_id', $old)->toBase()->update(['restored_from_id' => null]);
            ContentVersion::query()->whereIn('id', $old)->delete();
        }
    }

    private function locked(ReusableSection $section, int $lockVersion): ReusableSection
    {
        $fresh = ReusableSection::query()->with(['draftVersion', 'publishedVersion'])->lockForUpdate()->findOrFail($section->getKey());

        if ($fresh->lock_version !== $lockVersion) {
            throw new ContentConflictException('Someone else changed this section. Reload to see their changes.');
        }

        return $fresh;
    }

    /**
     * @param  array<int, mixed>  $blocks
     * @return list<array<string, mixed>>
     */
    private function withoutIds(array $blocks): array
    {
        return array_values(array_map(function (mixed $block) {
            $block = (array) $block;
            unset($block['id']);

            if (is_array($block['data']['columns'] ?? null)) {
                $block['data']['columns'] = array_map(fn ($column) => ['blocks' => $this->withoutIds((array) ($column['blocks'] ?? []))], $block['data']['columns']);
            }

            return $block;
        }, $blocks));
    }
}
