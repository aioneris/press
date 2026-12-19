<?php

namespace App\Services\Content;

use App\Enums\DraftStatus;
use App\Events\Content\ContentPublished;
use App\Events\Content\ContentUnpublished;
use App\Models\ContentVersion;
use App\Models\Entry;
use App\Models\Page;
use App\Models\Post;
use App\Models\User;
use App\Models\VersionedModel;
use App\Services\Apps\AccessRules;
use App\Services\Apps\Relationships;
use App\Services\Automations\Definition;
use App\Services\Automations\Outbox;
use App\Services\Content\Exceptions\InvalidWorkflowTransition;
use App\Services\Media\MediaUploader;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

/**
 * Everything that changes what the public website shows: publishing,
 * scheduling, unpublishing, archiving and deleting.
 *
 * Publishing swaps the published pointer to an immutable version inside a
 * transaction, so a failed publication always leaves the previous live
 * version in place. Events fire only after the transaction commits.
 */
class ContentPublisher extends ContentService
{
    /** @var list<class-string<VersionedModel>> */
    public const CONTENT_TYPES = [Page::class, Post::class, Entry::class];

    /**
     * Publish the current draft immediately. Any pending schedule is
     * cancelled so an older scheduled version cannot overwrite it later.
     */
    public function publish(User $actor, VersionedModel $content, ?int $expectedLockVersion = null): ContentVersion
    {
        $this->authorize($actor, 'publish', $content);
        $this->assertNotTrashed($content);

        $version = $content->draftVersion ?? throw new InvalidWorkflowTransition('There is no draft to publish.');
        $this->validator->validateForPublication($content, $version);

        return $this->guardSlug(fn () => DB::transaction(function () use ($actor, $content, $version, $expectedLockVersion) {
            $this->claim($content, $expectedLockVersion);
            $this->makeLive($content, $version, $actor, 'content.published');

            return $version;
        }));
    }

    /**
     * Schedule the current draft. Later edits create new draft versions and
     * never change what was scheduled.
     */
    public function schedule(
        User $actor,
        VersionedModel $content,
        DateTimeInterface $publishAt,
        ?int $expectedLockVersion = null,
    ): ContentVersion {
        $this->authorize($actor, 'publish', $content);
        $this->assertNotTrashed($content);

        $publishAt = Carbon::instance($publishAt)->utc();

        if ($publishAt->isPast()) {
            throw ValidationException::withMessages(['scheduled_at' => 'The publication time must be in the future.']);
        }

        $version = $content->draftVersion ?? throw new InvalidWorkflowTransition('There is no draft to schedule.');
        $this->validator->validateForPublication($content, $version);

        return DB::transaction(function () use ($actor, $content, $version, $publishAt, $expectedLockVersion) {
            $this->claim($content, $expectedLockVersion);

            $content->forceFill([
                'scheduled_version_id' => $version->getKey(),
                'scheduled_at' => $publishAt,
            ])->save();

            $this->audit->record('content.scheduled', $actor, $content, [
                'scheduled_at' => $publishAt->toIso8601String(),
            ] + $this->describe($content, $version), $version);

            return $version;
        });
    }

    public function cancelSchedule(User $actor, VersionedModel $content, ?int $expectedLockVersion = null): void
    {
        $this->authorize($actor, 'publish', $content);

        if ($content->scheduled_version_id === null) {
            throw new InvalidWorkflowTransition('Nothing is scheduled.');
        }

        DB::transaction(function () use ($actor, $content, $expectedLockVersion) {
            $this->claim($content, $expectedLockVersion);

            $version = $content->scheduledVersion;
            $content->forceFill(['scheduled_version_id' => null, 'scheduled_at' => null])->save();

            $this->audit->record('content.schedule_cancelled', $actor, $content, [], $version);
        });
    }

    /**
     * Remove content from the public website. Revision history is kept.
     */
    public function unpublish(User $actor, VersionedModel $content, ?int $expectedLockVersion = null): void
    {
        $this->authorize($actor, 'publish', $content);

        if (! $content->isLive()) {
            throw new InvalidWorkflowTransition('This content is not published.');
        }

        DB::transaction(function () use ($actor, $content, $expectedLockVersion) {
            $this->claim($content, $expectedLockVersion);
            $this->takeOffline($content, $actor, 'content.unpublished');
        });
    }

    /**
     * Take content offline and cancel any schedule, keeping it for reference.
     */
    public function archive(User $actor, VersionedModel $content, ?int $expectedLockVersion = null): void
    {
        $this->authorize($actor, 'publish', $content);

        if ($content->isArchived()) {
            throw new InvalidWorkflowTransition('This content is already archived.');
        }

        DB::transaction(function () use ($actor, $content, $expectedLockVersion) {
            $this->claim($content, $expectedLockVersion);
            $this->takeOffline($content, $actor, 'content.archived');
            $content->forceFill(['archived_at' => now()])->save();
        });
    }

    /**
     * Bring archived content back as an unpublished draft.
     */
    public function unarchive(User $actor, VersionedModel $content, ?int $expectedLockVersion = null): void
    {
        $this->authorize($actor, 'publish', $content);

        if (! $content->isArchived()) {
            throw new InvalidWorkflowTransition('This content is not archived.');
        }

        DB::transaction(function () use ($actor, $content, $expectedLockVersion) {
            $this->claim($content, $expectedLockVersion);
            $content->forceFill(['archived_at' => null])->save();
            $this->audit->record('content.unarchived', $actor, $content);
        });
    }

    /**
     * Soft-delete content. It is taken offline first; versions are kept so
     * it can be restored.
     */
    public function trash(User $actor, VersionedModel $content): void
    {
        $this->authorize($actor, 'delete', $content);
        $this->discard($actor, $content);
    }

    /**
     * A member takes down an entry of their own, if the collection lets
     * them. An editor can still restore it.
     */
    public function withdraw(User $member, Entry $entry): void
    {
        if (! app(AccessRules::class)->allowsEntry($member, $entry, 'delete')) {
            throw new AuthorizationException;
        }

        $this->discard($member, $entry);
    }

    private function discard(User $actor, VersionedModel $content): void
    {
        $this->assertNotTrashed($content);

        if ($content instanceof Entry) {
            app(Relationships::class)->assertFree(Entry::contentType(), $content->getKey());
        }

        DB::transaction(function () use ($actor, $content) {
            $this->claim($content, null);
            $this->takeOffline($content, $actor, 'content.deleted');
            $content->delete();
        });
    }

    /**
     * Restore soft-deleted content as an unpublished draft.
     */
    public function restoreTrashed(User $actor, VersionedModel $content): void
    {
        $this->authorize($actor, 'restore', $content);

        if (! $content->trashed()) {
            throw new InvalidWorkflowTransition('This content is not deleted.');
        }

        DB::transaction(function () use ($actor, $content) {
            $content->restore();
            $this->audit->record('content.restored', $actor, $content);
        });
    }

    /**
     * Publish every scheduled version whose time has come. Safe to run
     * repeatedly and concurrently: each item is re-checked under a row lock,
     * so a version is published at most once.
     *
     * @return array{published: int, failed: int}
     */
    public function publishDue(?Carbon $now = null): array
    {
        $now ??= now();
        $result = ['published' => 0, 'failed' => 0];

        foreach (self::CONTENT_TYPES as $class) {
            $ids = $class::query()
                ->whereNotNull('scheduled_version_id')
                ->where('scheduled_at', '<=', $now)
                ->orderBy('scheduled_at')
                ->pluck('id');

            foreach ($ids as $id) {
                $outcome = $this->publishScheduledItem($class, $id, $now);

                if ($outcome !== null) {
                    $result[$outcome]++;
                }
            }
        }

        return $result;
    }

    /**
     * @param  class-string<VersionedModel>  $class
     * @return 'published'|'failed'|null Null when there was nothing to do.
     */
    private function publishScheduledItem(string $class, int $id, Carbon $now): ?string
    {
        try {
            return $this->guardSlug(fn () => DB::transaction(function () use ($class, $id, $now) {
                /** @var VersionedModel|null $content */
                $content = $class::query()->lockForUpdate()->find($id);

                // Another worker got here first, or the schedule changed.
                if (! $content || $content->scheduled_version_id === null || $content->scheduled_at->gt($now)) {
                    return null;
                }

                $version = $content->scheduledVersion;
                $this->validator->validateForPublication($content, $version);

                $this->claim($content, null);
                $this->makeLive($content, $version, null, 'content.published_on_schedule');

                return 'published';
            }));
        } catch (ValidationException $e) {
            $this->recordScheduleFailure($class, $id, $e->errors());

            return 'failed';
        } catch (Throwable $e) {
            // Leave the schedule in place so the next run retries it.
            Log::error('Scheduled publication failed; it will be retried.', [
                'content_type' => $class::contentType(),
                'content_id' => $id,
                'exception' => $e->getMessage(),
            ]);

            return 'failed';
        }
    }

    /**
     * The scheduled version can no longer be published as-is (e.g. its URL
     * was taken). Clear the schedule so it is not retried every minute, and
     * record why. The previous live version stays online.
     *
     * @param  class-string<VersionedModel>  $class
     * @param  array<string, list<string>>  $errors
     */
    private function recordScheduleFailure(string $class, int $id, array $errors): void
    {
        DB::transaction(function () use ($class, $id, $errors) {
            $content = $class::query()->lockForUpdate()->find($id);

            if (! $content || $content->scheduled_version_id === null) {
                return;
            }

            $version = $content->scheduledVersion;
            $this->claim($content, null);
            $content->forceFill(['scheduled_version_id' => null, 'scheduled_at' => null])->save();

            $this->audit->record('content.schedule_failed', null, $content, ['errors' => $errors], $version);
        });

        Log::warning('Scheduled publication was rejected by validation.', [
            'content_type' => $class::contentType(),
            'content_id' => $id,
            'errors' => $errors,
        ]);
    }

    private function makeLive(VersionedModel $content, ContentVersion $version, ?User $actor, string $action): void
    {
        $previousSlug = $content->published_slug;
        $first = $content->first_published_at === null;
        $cancelledSchedule = $content->scheduled_version_id !== null && $content->scheduled_version_id !== $version->getKey()
            ? $content->scheduled_version_id
            : null;

        $content->forceFill([
            'published_version_id' => $version->getKey(),
            'published_slug' => $version->get('slug'),
            'published_visibility' => $version->get('visibility'),
            'published_at' => now(),
            'first_published_at' => $content->first_published_at ?? now(),
            'scheduled_version_id' => null,
            'scheduled_at' => null,
            'archived_at' => null,
            ...$content->publishedColumns($version),
        ]);

        if ($content->draft_version_id === $version->getKey()) {
            $content->draft_status = DraftStatus::Draft;
        }

        $content->save();
        $content->syncPublishedRelations($version);
        $content->setRelation('publishedVersion', $version);

        $this->audit->record($action, $actor, $content, $this->describe($content, $version) + array_filter([
            'cancelled_scheduled_version_id' => $cancelledSchedule,
        ]), $version);

        try {
            app(MediaUploader::class)->release(array_values(array_unique($this->mediaReferences->extract($version->content))));
        } catch (ValidationException $e) {
            // Storage trouble. On schedule, the next run tries again instead of giving up.
            throw $actor === null ? new RuntimeException($e->getMessage(), previous: $e) : $e;
        }

        if ($content instanceof Entry) {
            app(Outbox::class)->record(Definition::PUBLISHED, $content, ['first' => $first]);
        }

        ContentPublished::dispatch(
            $content::contentType(),
            $content->getKey(),
            $version->getKey(),
            $previousSlug,
            $version->get('slug'),
        );
    }

    private function takeOffline(VersionedModel $content, User $actor, string $action): void
    {
        $slug = $content->published_slug;
        $wasLive = $content->published_version_id !== null;

        $content->forceFill([
            'published_version_id' => null,
            'published_slug' => null,
            'published_visibility' => null,
            'published_at' => null,
            'scheduled_version_id' => null,
            'scheduled_at' => null,
            ...$content->publishedColumns(null),
        ])->save();

        $content->syncPublishedRelations(null);

        $this->audit->record($action, $actor, $content, array_filter(['slug' => $slug]));

        if ($wasLive) {
            ContentUnpublished::dispatch($content::contentType(), $content->getKey(), $slug);
        }
    }

    private function assertNotTrashed(VersionedModel $content): void
    {
        if ($content->trashed()) {
            throw new InvalidWorkflowTransition('Deleted content must be restored first.');
        }
    }

    /**
     * Two items racing for the same URL: the database's unique index is the
     * final arbiter. Report it as a normal validation error.
     *
     * @template T
     *
     * @param  callable(): T  $callback
     * @return T
     */
    private function guardSlug(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (UniqueConstraintViolationException) {
            throw ValidationException::withMessages(['slug' => 'Another published item already uses this URL.']);
        }
    }
}
