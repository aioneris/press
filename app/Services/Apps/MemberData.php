<?php

namespace App\Services\Apps;

use App\Models\AppNotification;
use App\Models\AppRecord;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\Media;
use App\Models\User;
use App\Services\Collections\Collections;
use App\Services\Website\PublicCache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Everything the website's app holds about one member: a copy of it for
 * them, and deleting it.
 */
class MemberData
{
    public function __construct(
        private readonly Records $records,
        private readonly Collections $collections,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function export(User $member): array
    {
        $records = AppRecord::query()->with(['collection.schema', 'files', 'events'])->where('user_id', $member->getKey())->orderBy('id')->get();
        $entries = Entry::query()->withTrashed()->with(['collection.schema', 'draftVersion'])->where('author_id', $member->getKey())->orderBy('id')->get();

        return [
            'account' => ['name' => $member->name, 'email' => $member->email, 'created_at' => $member->created_at?->toIso8601String()],
            'roles' => $member->appRoles()->pluck('name')->all(),
            'messages' => AppNotification::query()->where('user_id', $member->getKey())->orderBy('id')->get()->map(fn (AppNotification $message) => ['text' => $message->text, 'at' => $message->created_at?->toIso8601String()])->all(),
            'records' => $records->map(fn (AppRecord $record) => [
                'collection' => $record->collection->name,
                'id' => $record->getKey(),
                'status' => $record->status,
                'values' => $record->values,
                'files' => $record->files->map(fn ($file) => ['field' => $file->field_key, 'name' => $file->filename, 'size' => $file->size])->all(),
                'history' => $record->events->map(fn ($event) => ['event' => $event->event, 'details' => $event->details, 'at' => $event->created_at?->toIso8601String()])->all(),
                'created_at' => $record->created_at?->toIso8601String(),
                'updated_at' => $record->updated_at?->toIso8601String(),
            ])->all(),
            'entries' => $entries->map(fn (Entry $entry) => [
                'collection' => $entry->collection->name,
                'id' => $entry->getKey(),
                'title' => $entry->draftVersion?->get('title') ?? $entry->published_title,
                'summary' => $entry->draftVersion?->get('excerpt'),
                'values' => $entry->draftVersion?->get('values', []) ?? [],
                'live' => $entry->isLive(),
                'created_at' => $entry->created_at?->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * What happens to a member's items when the account goes, as each
     * collection says. Records that stay lose their owner. Entries by staff
     * are the website's own content and stay.
     *
     * @param  bool  $all  Delete them all, whatever the collections say.
     */
    public function erase(User $member, bool $all = false): void
    {
        AppNotification::query()->where('user_id', $member->getKey())->delete();
        $owned = fn (string $model) => $model::query()->when($model === Entry::class, fn ($q) => $q->withTrashed());
        $ids = [
            ...$owned(AppRecord::class)->where('user_id', $member->getKey())->distinct()->pluck('collection_id')->all(),
            ...$owned(Entry::class)->where('author_id', $member->getKey())->distinct()->pluck('collection_id')->all(),
        ];

        if ($ids === [] && ! $member->appRoles()->exists()) {
            return;
        }

        $live = false;
        $media = [];

        DB::transaction(function () use ($member, $ids, $all, &$live, &$media): void {
            foreach (ContentCollection::query()->with('schema')->whereKey(array_unique($ids))->get() as $collection) {
                $delete = $all || $collection->app()['on_account_delete'] === 'delete';

                if ($collection->holdsRecords()) {
                    $delete ? $this->eraseRecords($member, $collection) : $collection->records()->where('user_id', $member->getKey())->toBase()->update(['user_id' => null]);
                } elseif ($delete && ($all || $member->isStandardUser())) {
                    $live = $this->eraseEntries($member, $collection) || $live;
                }
            }

            $member->appRoles()->detach();

            if ($live || $all) {
                // Pictures and files they uploaded with their entries, unless something else uses them now.
                $media = Media::query()->where('uploaded_by', $member->getKey())->whereDoesntHave('references')->get()->all();
                $member->isStandardUser() ?: $media = [];
                array_map(fn (Media $item) => $item->delete(), $media);
            }
        });

        foreach ($media as $item) {
            Storage::disk($item->disk)->delete($item->filePaths());
        }

        if ($live) {
            app(PublicCache::class)->flush();
        }
    }

    private function eraseRecords(User $member, ContentCollection $collection): void
    {
        $removing = [];

        foreach ($collection->records()->where('user_id', $member->getKey())->pluck('id') as $id) {
            $record = AppRecord::query()->find($id);

            if ($record !== null) {
                $this->records->remove($record->setRelation('collection', $collection), force: true, removing: $removing);
            }
        }
    }

    private function eraseEntries(User $member, ContentCollection $collection): bool
    {
        $ids = $collection->entries()->withTrashed()->where('author_id', $member->getKey())->pluck('id')->all();

        foreach ($ids as $id) {
            $this->records->forgetTarget(Entry::contentType(), $id);
        }

        $this->collections->purgeEntries($ids);

        return $ids !== [];
    }
}
