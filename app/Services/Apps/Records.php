<?php

namespace App\Services\Apps;

use App\Enums\EntryFieldType;
use App\Events\Apps\RecordCreated;
use App\Events\Apps\RecordStatusChanged;
use App\Models\AppFile;
use App\Models\AppNotification;
use App\Models\AppRecord;
use App\Models\AppRecordEvent;
use App\Models\AppRecordValue;
use App\Models\CollectionLink;
use App\Models\ContentCollection;
use App\Models\User;
use App\Services\Automations\Definition;
use App\Services\Automations\Outbox;
use App\Services\Collections\EntryFields;
use App\Services\Content\Exceptions\ContentConflictException;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The only place records are made, changed, moved to another status or
 * deleted. Access rules are checked here on every call, whatever the page
 * or form showed. The owner and the status are never taken from input.
 *
 * Two ways in: members (and staff on the website) reach only fields the
 * rules let them change; the admin panel ($panel) reaches all of them.
 */
class Records
{
    public function __construct(
        private readonly AccessRules $access,
        private readonly EntryFields $fields,
        private readonly Relationships $relationships,
        private readonly RecordFiles $files,
        private readonly Outbox $outbox,
    ) {}

    /**
     * @param  array<string, mixed>  $values  As stored; unknown and forbidden fields are refused.
     * @param  array<string, UploadedFile>  $uploads  By field key.
     * @param  array<string, list<int>>  $given  Links the page filled in (Relationships::check()).
     *
     * @throws ValidationException|AuthorizationException
     */
    public function create(?User $actor, ContentCollection $collection, array $values, array $uploads = [], bool $panel = false, ?User $owner = null, array $given = []): AppRecord
    {
        $this->assertRecords($collection);

        if ($panel) {
            Gate::forUser($actor)->authorize('create', AppRecord::class);
        } elseif (! $this->access->canCreate($actor, $collection)) {
            throw new AuthorizationException;
        }

        $record = new AppRecord;
        $record->forceFill([
            'collection_id' => $collection->getKey(),
            'user_id' => $panel ? $owner?->getKey() : AccessRules::member($actor)?->getKey(),
            'status' => $collection->app()['statuses'][0]['key'] ?? null,
            'values' => [],
        ]);
        $record->setRelation('collection', $collection);

        return $this->write($actor, $record, $values, $uploads, $this->writable($actor, $collection, null, $panel), $panel, given: $given);
    }

    /**
     * Change some fields. Fields that are not in $values stay as they are.
     *
     * @param  array<string, mixed>  $values
     * @param  array<string, UploadedFile>  $uploads
     *
     * @throws ValidationException|AuthorizationException|ContentConflictException
     */
    public function update(User $actor, AppRecord $record, array $values, array $uploads, int $lockVersion, bool $panel = false): AppRecord
    {
        $this->authorize($actor, $record, 'update', $panel);

        return $this->write($actor, $record, $values, $uploads, $this->writable($actor, $record->collection, $record, $panel), $panel, $lockVersion);
    }

    /**
     * Move the record to another status through one of the collection's
     * moves.
     *
     * @throws ValidationException|AuthorizationException|ContentConflictException
     */
    public function move(User $actor, AppRecord $record, string $key, int $lockVersion, bool $panel = false): AppRecord
    {
        $move = array_column($this->moves($actor, $record, $panel), null, 'key')[$key] ?? null;

        if ($move === null) {
            throw new AuthorizationException;
        }

        return $this->changeStatus($actor, $record, $move['to'], $lockVersion);
    }

    // What automations do (App\Services\Automations\Runner). Their definition is what they may do,
    // checked when staff saved it; every value is checked here like anybody else's.

    /**
     * @param  array<string, mixed>  $values
     *
     * @throws ValidationException
     */
    public function createByAutomation(ContentCollection $collection, array $values, ?User $owner): AppRecord
    {
        $this->assertRecords($collection);
        $record = (new AppRecord)->forceFill([
            'collection_id' => $collection->getKey(), 'user_id' => $owner?->getKey(),
            'status' => $collection->app()['statuses'][0]['key'] ?? null, 'values' => [],
        ])->setRelation('collection', $collection);
        $fields = array_column($collection->fields(), null, 'key');

        // Every field, so one that must be filled in and is not is noticed.
        return $this->write(null, $record, $values + array_fill_keys(array_keys($fields), null), [], $fields, true);
    }

    /**
     * @param  array<string, mixed>  $values
     * @return bool False when nothing had to change.
     *
     * @throws ValidationException|ContentConflictException
     */
    public function setByAutomation(AppRecord $record, array $values): bool
    {
        if (array_intersect_key($record->values, $values) == $values) {
            return false;
        }

        $this->write(null, $record, $values, [], array_column($record->collection->fields(), null, 'key'), true, $record->lock_version);

        return true;
    }

    /**
     * @return bool False when it has the status already.
     *
     * @throws ValidationException|ContentConflictException
     */
    public function moveByAutomation(AppRecord $record, string $status): bool
    {
        if (! in_array($status, array_column($record->collection->app()['statuses'], 'key'), true)) {
            throw ValidationException::withMessages(['status' => 'The status it sets is gone.']);
        }

        if ($record->status === $status) {
            return false;
        }

        $this->changeStatus(null, $record, $status, $record->lock_version);

        return true;
    }

    /**
     * Moves this person can make now.
     *
     * @return list<array{key: string, label: string, from: list<string>, to: string, by: list<string>}>
     */
    public function moves(?User $actor, AppRecord $record, bool $panel = false): array
    {
        if ($actor === null) {
            return [];
        }

        $staff = $panel ? Gate::forUser($actor)->allows('update', $record) : $this->access->staff($actor, 'update');

        // Somebody who cannot open the record cannot move it either.
        if (! $staff && ! $this->access->allows($actor, $record, 'view')) {
            return [];
        }

        // A closed record is reopened by staff, or by a button that names the closed status.
        $closed = ! $staff && in_array($record->status, array_column(array_filter($record->collection->app()['statuses'], fn (array $status) => $status['locked']), 'key'), true);

        return array_values(array_filter($record->collection->app()['moves'], fn (array $move) => $move['to'] !== $record->status
            && (($move['from'] === [] && ! $closed) || in_array($record->status, $move['from'], true))
            && ($staff || $this->access->matches($move['by'], $actor, $record))));
    }

    /**
     * Delete a record with its files and history, and do what linked
     * fields say should happen to the records on the other side.
     *
     * @throws ValidationException|AuthorizationException
     */
    public function delete(User $actor, AppRecord $record, bool $panel = false): void
    {
        $this->authorize($actor, $record, 'delete', $panel);

        DB::transaction(fn () => $this->remove($record));
    }

    /**
     * Delete without a person asking: a closed account, or a deleted
     * collection. Runs in the caller's transaction.
     *
     * @param  bool  $force  Delete even when a link says it must stay; the link is cleared.
     * @param  array<int, bool>  $removing  Records already on their way out.
     *
     * @throws ValidationException
     */
    public function remove(AppRecord $record, bool $force = false, array &$removing = []): void
    {
        if (isset($removing[$record->id])) {
            return;
        }

        $removing[$record->id] = true;
        $affected = $this->relationships->affected(AppRecord::TYPE, $record->getKey());

        if (! $force) {
            $blocking = array_filter($affected['block'], fn (CollectionLink $link) => ! isset($removing[$link->source_id]));

            if ($blocking !== []) {
                $this->relationships->assertFree(AppRecord::TYPE, $record->getKey());
            }
        }

        foreach ($affected['delete'] as $link) {
            $source = $link->source_type === AppRecord::TYPE ? AppRecord::query()->find($link->source_id) : null;
            $source === null ?: $this->remove($source, $force, $removing);
        }

        foreach ([...$affected['clear'], ...$affected['block']] as $link) {
            $this->unlink($link);
        }

        $this->relationships->write(AppRecord::TYPE, $record->getKey(), $record->collection, []);
        $this->files->delete($record->files()->get());
        AppNotification::forget(AppRecord::TYPE, [$record->getKey()]);
        $record->delete();
    }

    /**
     * Take out every link to something that is gone for good.
     */
    public function forgetTarget(string $targetType, int $targetId): void
    {
        foreach (CollectionLink::query()->where('target_type', $targetType)->where('target_id', $targetId)->get() as $link) {
            $this->unlink($link);
        }
    }

    /**
     * Fields this person may fill in: shown to them, and theirs to change.
     *
     * @return array<string, array<string, mixed>>
     */
    public function writable(?User $actor, ContentCollection $collection, ?AppRecord $record, bool $panel = false): array
    {
        $fields = array_column($collection->fields(), null, 'key');

        if ($panel) {
            return $fields;
        }

        $staff = $this->access->staff($actor, $record === null ? 'create' : 'update');

        return array_filter($this->readable($actor, $collection, $record), fn (array $field) => $staff
            || $field['change'] === [] || $this->matches($field['change'], $actor, $record));
    }

    /**
     * Fields of a record this person may see. Private fields stay in the
     * admin panel.
     *
     * @param  list<string>  $only  Look at these alone. Empty: all.
     * @return array<string, array<string, mixed>>
     */
    public function readable(?User $actor, ContentCollection $collection, ?AppRecord $record, array $only = []): array
    {
        $staff = $this->access->staff($actor, 'view');
        $fields = $collection->publicFields();

        return array_filter($only === [] ? $fields : array_intersect_key($fields, array_flip($only)), fn (array $field) => $staff
            || $field['see'] === [] || $this->matches($field['see'], $actor, $record));
    }

    /**
     * Refresh what lists read after a collection's fields or settings changed.
     */
    public function rebuild(ContentCollection $collection): void
    {
        $collection->records()->lazyById(200)->each(function (AppRecord $record) use ($collection): void {
            $record->setRelation('collection', $collection);

            DB::transaction(function () use ($record): void {
                AppRecord::query()->whereKey($record->getKey())->toBase()->update($this->derived($record));
                $this->index($record);
            });
        });
    }

    // ---------------------------------------------------------------------

    /**
     * Somebody making a record is its owner before it exists.
     *
     * @param  list<string>  $rules
     */
    private function matches(array $rules, ?User $actor, ?AppRecord $record): bool
    {
        return ($record === null && in_array('owner', $rules, true)) || $this->access->matches($rules, $actor, $record);
    }

    /**
     * @param  array<string, mixed>  $values
     * @param  array<string, UploadedFile>  $uploads
     * @param  array<string, array<string, mixed>>  $writable
     * @param  array<string, list<int>>  $given
     */
    private function write(?User $actor, AppRecord $record, array $values, array $uploads, array $writable, bool $panel, ?int $lockVersion = null, array $given = []): AppRecord
    {
        $collection = $record->collection;

        if ($unknown = array_diff([...array_keys($values), ...array_keys($uploads)], array_keys($writable))) {
            throw ValidationException::withMessages(['values' => 'Unknown field ['.implode(', ', $unknown).'].']);
        }

        $previous = (array) $record->values;
        $checked = [];

        foreach ($uploads as $key => $upload) {
            $checked[$key] = $this->files->check($writable[$key], $upload);
        }

        foreach ($writable as $key => $field) {
            $media = EntryFieldType::from($field['type'])->isMedia();

            // A file is only ever added by uploading it, so an ID from outside can just keep or remove the one there.
            if ($media && array_key_exists($key, $values) && $values[$key] !== null && $values[$key] !== ($previous[$key] ?? null)) {
                throw ValidationException::withMessages(["values.{$key}" => __('Choose the file again.')]);
            }
        }

        // Only what was asked for is checked: somebody who cannot see a field cannot be held up by it.
        $asked = [...array_keys($values), ...array_keys($uploads)];
        $fields = array_values(array_filter($collection->fields(), fn (array $field) => in_array($field['key'], $asked, true)));

        // A placeholder passes the check for an upload that is stored further down.
        $next = $this->fields->validate($fields, array_replace($values, array_map(fn () => 1, $checked)), $previous);
        $this->relationships->check($fields, $next, $previous, $actor, $panel, $given);

        $stored = [];

        try {
            return DB::transaction(function () use ($actor, $record, $previous, $next, $checked, $lockVersion, $collection, &$stored): AppRecord {
                $new = ! $record->exists;
                $this->assertOnce($actor, $record, $next, $previous);
                $new ? $record->save() : $this->claim($record, (int) $lockVersion);

                foreach ($checked as $key => $upload) {
                    $stored[] = $file = $this->files->store($record, $key, $upload);
                    $next[$key] = $file->getKey();
                }

                $changed = array_keys(array_filter($next, fn ($value, $key) => $value !== ($previous[$key] ?? null), ARRAY_FILTER_USE_BOTH));
                $record->forceFill(['values' => $next, 'schema_id' => $collection->active_schema_id]);
                $record->forceFill($this->derived($record))->save();
                $this->index($record);

                // Files that were replaced or removed.
                $kept = array_map(fn (AppFile $file) => $file->getKey(), $stored);
                $this->files->delete($record->files()->whereNotIn('id', $kept)->get()->filter(fn (AppFile $file) => ($next[$file->field_key] ?? null) !== $file->getKey()));

                if ($new) {
                    $this->log($record, $actor, AppRecordEvent::CREATED);
                    $this->outbox->record(Definition::CREATED, $record);
                    RecordCreated::dispatch($record, $actor);
                } elseif ($changed !== []) {
                    $this->log($record, $actor, AppRecordEvent::UPDATED, ['fields' => $changed]);
                }

                return $record;
            });
        } catch (Throwable $e) {
            $this->files->forget($stored);

            throw $e;
        }
    }

    /**
     * Call it first in the transaction: the person is locked before anything
     * is read or written, so two forms sent at once come one after the other.
     *
     * @param  array<string, mixed>  $next
     * @param  array<string, mixed>  $previous
     *
     * @throws ValidationException
     */
    private function assertOnce(?User $actor, AppRecord $record, array $next, array $previous): void
    {
        $owner = $record->user_id;
        $added = [];

        foreach ($owner === null ? [] : $record->collection->fields() as $field) {
            // Only new links: a record that was there before the rule can still be changed.
            $links = $field['once'] ? array_diff((array) ($next[$field['key']] ?? []), (array) ($previous[$field['key']] ?? [])) : [];
            $links === [] ?: $added[] = [$field, array_map(intval(...), $links)];
        }

        if ($owner === null || $added === []) {
            return;
        }

        User::query()->withTrashed()->whereKey($owner)->lockForUpdate()->value('id');

        foreach ($added as [$field, $links]) {
            if ($this->relationships->taken($owner, $record->collection, $field, $links, $record->exists ? $record->getKey() : null)) {
                throw ValidationException::withMessages(["values.{$field['key']}" => $actor?->getKey() === $owner
                    ? __('You have already sent one for this.')
                    : __('This person already has one for this.')]);
            }
        }
    }

    /**
     * @return array{label: string|null, search_text: string}
     */
    private function derived(AppRecord $record): array
    {
        $fields = array_column($record->collection->fields(), null, 'key');
        $title = $fields[$record->collection->app()['title_field'] ?? ''] ?? null;
        $values = $this->fields->resolve(array_values($fields), (array) $record->values);
        $label = $title === null ? null : $this->fields->text($title, $values[$title['key']]);
        $search = $this->fields->searchText(array_values($fields), $values);

        return ['label' => blank($label) ? null : mb_substr((string) $label, 0, 191), 'search_text' => mb_strtolower(trim($label.' '.$search))];
    }

    private function index(AppRecord $record): void
    {
        // By ID, and only when there are any: see Relationships::write().
        $old = AppRecordValue::query()->where('record_id', $record->getKey())->pluck('id');
        $old->isEmpty() ?: AppRecordValue::query()->whereKey($old)->delete();
        $rows = [];

        foreach ($record->collection->fields() as $field) {
            // Numbers, dates and choices always: totals add them up, and automations count from dates.
            $index = EntryFieldType::from($field['type'])->filterable() || $field['sortable'] ? $this->fields->indexValue($field, $record->values[$field['key']] ?? $field['default']) : null;

            if ($index !== null) {
                $rows[] = [
                    'record_id' => $record->getKey(), 'collection_id' => $record->collection_id, 'field_key' => $field['key'],
                    'string_value' => null, 'number_value' => null, 'date_value' => null, $index['column'] => $index['value'],
                ];
            }
        }

        if ($rows !== []) {
            AppRecordValue::query()->insert($rows);
        }

        $this->relationships->write(AppRecord::TYPE, $record->getKey(), $record->collection, (array) $record->values);
    }

    private function changeStatus(?User $actor, AppRecord $record, string $to, int $lockVersion): AppRecord
    {
        return DB::transaction(function () use ($actor, $record, $to, $lockVersion): AppRecord {
            $from = $record->status;
            $this->claim($record, $lockVersion);
            $record->forceFill(['status' => $to])->save();
            $this->log($record, $actor, AppRecordEvent::MOVED, ['from' => $from, 'to' => $to]);
            $this->outbox->record(Definition::STATUS_CHANGED, $record, ['from' => $from, 'to' => $to]);
            RecordStatusChanged::dispatch($record, $from, $to, $actor);

            return $record;
        });
    }

    /**
     * Take one link out of the record that holds it.
     */
    private function unlink(CollectionLink $link): void
    {
        $source = $link->source_type === AppRecord::TYPE ? AppRecord::query()->lockForUpdate()->find($link->source_id) : null;

        if ($source !== null) {
            $values = $source->values;
            $values[$link->field_key] = array_values(array_diff((array) ($values[$link->field_key] ?? []), [$link->target_id])) ?: null;
            $source->forceFill(['values' => $values, 'lock_version' => $source->lock_version + 1])->save();
        }

        $link->delete();
    }

    /**
     * Take the next change, or say that somebody else saved first.
     */
    private function claim(AppRecord $record, int $expected): void
    {
        // Permissions were checked on the row as it was loaded, so that must be the row that changes.
        $claimed = $record->lock_version !== $expected ? 0 : AppRecord::query()->whereKey($record->getKey())->where('lock_version', $expected)->update(['lock_version' => $expected + 1]);

        if ($claimed !== 1) {
            throw ContentConflictException::forStaleVersion();
        }

        $record->refresh();
    }

    /**
     * @param  array<string, mixed>|null  $details
     */
    private function log(AppRecord $record, ?User $actor, string $event, ?array $details = null): void
    {
        $run = $this->outbox->run();
        $details = $run === null ? $details : (array) $details + ['automation' => $run->automation->name];

        AppRecordEvent::query()->create(['record_id' => $record->getKey(), 'user_id' => $actor?->getKey(), 'event' => $event, 'details' => $details]);
    }

    private function authorize(User $actor, AppRecord $record, string $ability, bool $panel): void
    {
        if ($panel) {
            Gate::forUser($actor)->authorize($ability, $record);
        } elseif (! $this->access->allows($actor, $record, $ability)) {
            throw new AuthorizationException;
        }
    }

    private function assertRecords(ContentCollection $collection): void
    {
        if (! $collection->holdsRecords()) {
            throw ValidationException::withMessages(['collection' => 'This collection is published content, not records.']);
        }
    }
}
