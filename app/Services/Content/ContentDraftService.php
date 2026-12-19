<?php

namespace App\Services\Content;

use App\Blocks\BlockRegistry;
use App\Enums\DraftStatus;
use App\Models\ContentVersion;
use App\Models\User;
use App\Models\VersionedModel;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Creating content and editing drafts. Nothing here changes what the public
 * website shows; see ContentPublisher for that.
 */
class ContentDraftService extends ContentService
{
    /**
     * Fields of an entry to check when not all of them were asked for (see
     * App\Services\Apps\MemberEntries).
     *
     * @var list<string>|null
     */
    protected ?array $checkedFields = null;

    /**
     * @param  class-string<VersionedModel>  $class
     * @param  array<string, mixed>  $input
     */
    public function create(User $actor, string $class, array $input, ?string $changeDescription = null): VersionedModel
    {
        $this->authorize($actor, 'create', $class);

        return $this->storeNew($actor, $class, $input, null, $changeDescription ?? 'Created');
    }

    /**
     * @param  class-string<VersionedModel>  $class
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>|null  $previous  Snapshot whose password hash may be kept.
     */
    private function storeNew(User $actor, string $class, array $input, ?array $previous, string $changeDescription): VersionedModel
    {
        $snapshot = $this->validator->validate($class, $input, null, $previous, $actor, $this->checkedFields);

        return DB::transaction(function () use ($actor, $class, $snapshot, $changeDescription) {
            /** @var VersionedModel $content */
            $content = new $class;
            $content->forceFill([
                ...$class::identityColumns($snapshot),
                'author_id' => $actor->getKey(),
                'draft_status' => DraftStatus::Draft,
                'lock_version' => 0,
            ])->save();

            $version = $this->createVersion($content, $snapshot, $actor, $changeDescription);

            $content->forceFill([
                'draft_version_id' => $version->getKey(),
                'draft_slug' => $snapshot['slug'],
                'draft_title' => $snapshot['title'],
            ])->save();

            $this->audit->record('content.created', $actor, $content, $this->describe($content, $version), $version);

            return $content;
        });
    }

    /**
     * Save a new draft version. The live version, if any, is untouched.
     * Editing resets the draft's review status.
     *
     * @param  array<string, mixed>  $input
     */
    public function saveDraft(
        User $actor,
        VersionedModel $content,
        array $input,
        int $expectedLockVersion,
        ?string $changeDescription = null,
    ): ContentVersion {
        $this->authorize($actor, 'update', $content);

        $snapshot = $this->validator->validate(
            $content::class,
            $input,
            $content,
            $content->draftVersion?->content,
            $actor,
            $this->checkedFields,
        );

        return DB::transaction(function () use ($actor, $content, $snapshot, $expectedLockVersion, $changeDescription) {
            $this->claim($content, $expectedLockVersion);

            $version = $this->createVersion($content, $snapshot, $actor, $changeDescription);

            $content->forceFill([
                'draft_version_id' => $version->getKey(),
                'draft_slug' => $snapshot['slug'],
                'draft_title' => $snapshot['title'],
                'draft_status' => DraftStatus::Draft,
            ])->save();

            return $version;
        });
    }

    /**
     * Copy an earlier version into a new draft. The live website keeps
     * showing the published version until the restored draft is published.
     */
    public function restoreRevision(
        User $actor,
        VersionedModel $content,
        ContentVersion $revision,
        int $expectedLockVersion,
    ): ContentVersion {
        $this->authorize($actor, 'update', $content);

        if ($revision->versionable_type !== $content->getMorphClass() || $revision->versionable_id !== $content->getKey()) {
            throw new InvalidArgumentException('The revision does not belong to this content.');
        }

        $input = $this->inputFromSnapshot($revision->content);
        $snapshot = $this->validator->validate($content::class, $input, $content, $revision->content, $actor);

        return DB::transaction(function () use ($actor, $content, $revision, $snapshot, $expectedLockVersion) {
            $this->claim($content, $expectedLockVersion);

            $version = $this->createVersion(
                $content,
                $snapshot,
                $actor,
                "Restored from version {$revision->version_number}",
                $revision,
            );

            $content->forceFill([
                'draft_version_id' => $version->getKey(),
                'draft_slug' => $snapshot['slug'],
                'draft_title' => $snapshot['title'],
                'draft_status' => DraftStatus::Draft,
            ])->save();

            $this->audit->record('content.revision_restored', $actor, $content, [
                'restored_version' => $revision->version_number,
                'new_version' => $version->version_number,
            ], $version);

            return $version;
        });
    }

    /**
     * Create an unpublished copy of the current draft with a free slug.
     */
    public function duplicate(User $actor, VersionedModel $content): VersionedModel
    {
        $this->authorize($actor, 'view', $content);
        $this->authorize($actor, 'create', $content::class);

        $source = $content->draftVersion->content ?? throw ValidationException::withMessages([
            'content' => 'There is no draft to copy.',
        ]);

        $input = $this->inputFromSnapshot($source);
        $input['title'] = mb_substr($source['title'].' (copy)', 0, 200);
        $input['slug'] = $this->freeSlug($content::class, $source['slug'].'-copy', $source);

        if (array_key_exists('author_id', $input)) {
            $input['author_id'] = $actor->getKey();
        }

        return $this->storeNew($actor, $content::class, $input, $source, "Duplicated from #{$content->getKey()}");
    }

    /**
     * Turn a stored snapshot back into editor input (secrets excluded).
     *
     * @param  array<string, mixed>  $snapshot
     * @return array<string, mixed>
     */
    public function inputFromSnapshot(array $snapshot): array
    {
        unset($snapshot['password_hash'], $snapshot['reading_time_minutes']);

        $snapshot['blocks'] = app(BlockRegistry::class)->upgrade($snapshot['blocks'] ?? []);

        return $snapshot;
    }

    /**
     * @param  class-string<VersionedModel>  $class
     * @param  array<string, mixed>  $snapshot
     */
    protected function freeSlug(string $class, string $base, array $snapshot): string
    {
        $base = mb_substr($base, 0, 110);
        $slug = $base;
        $suffix = 2;

        while ($class::slugPeers($snapshot)->withTrashed()->where(fn ($q) => $q->where('draft_slug', $slug)->orWhere('published_slug', $slug))->exists()) {
            $slug = "{$base}-{$suffix}";
            $suffix++;
        }

        return $slug;
    }
}
