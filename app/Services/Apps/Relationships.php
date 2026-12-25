<?php

namespace App\Services\Apps;

use App\Enums\ContentVisibility;
use App\Enums\EntryFieldType;
use App\Models\AppRecord;
use App\Models\CollectionLink;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\User;
use App\Support\Features;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;

/**
 * Fields that link to another collection: what may be linked, what a link
 * shows to whom, and what happens when the other side goes. A target the
 * person may not see never shows its name, not even in a list of choices.
 */
class Relationships
{
    /** Choices offered in a form. */
    public const MAX_CHOICES = 200;

    /** @var array<string, ContentCollection|null> */
    private array $collections = [];

    /** @var array<string, array<int, Entry|AppRecord|null>> Looked up for a list (prepare()): by field target and viewer, then ID. */
    private array $prepared = [];

    public function __construct(private readonly AccessRules $access) {}

    public function target(array $field): ?ContentCollection
    {
        $key = (string) ($field['target'] ?? '');

        return $this->collections[$key] ??= ContentCollection::query()->with('schema')->where('key', $key)->first();
    }

    /**
     * Links as any visitor sees them: published, public entries only.
     *
     * @param  array<string, mixed>  $field
     * @param  array<array-key, mixed>  $ids
     * @return list<array{label: string, url: string|null}>
     */
    public function published(array $field, array $ids): array
    {
        $target = $this->target($field);

        if ($target === null || $target->holdsRecords() || $ids === []) {
            return [];
        }

        $found = Entry::query()->listed()->where('collection_id', $target->getKey())->whereKey($ids)->get()->keyBy('id');

        return array_values(array_filter(array_map(fn ($id) => ($entry = $found->get($id)) === null ? null : $this->entry($target, $entry), array_values($ids))));
    }

    /**
     * Links as one person sees them. Targets that are gone, or that the
     * person may not see, become one "no longer available".
     *
     * @param  array<string, mixed>  $field
     * @param  array<array-key, mixed>  $ids
     * @return list<array{label: string, url: string|null}>
     */
    public function visible(array $field, array $ids, ?User $viewer, bool $staff = false): array
    {
        if ($ids === []) {
            return [];
        }

        $target = $this->target($field);
        $prepared = $staff ? null : ($this->prepared[$this->viewKey($field, $viewer)] ?? null);
        $found = match (true) {
            $target === null => [],
            $prepared !== null && array_diff($ids, array_keys($prepared)) === [] => $prepared,
            default => $this->open($target, $viewer, $staff, linked: true)->whereKey($ids)->get()->keyBy('id')->all(),
        };
        $links = [];

        foreach ($ids as $id) {
            $item = $found[$id] ?? null;

            if ($target !== null && $item !== null) {
                $links[] = $this->link($target, $item);
            }
        }

        return count($links) === count($ids) ? $links : [...$links, ['label' => __('No longer available'), 'url' => null]];
    }

    /**
     * Look up in one query what many items link to, for visible() after it.
     *
     * @param  array<string, mixed>  $field
     * @param  array<array-key, mixed>  $ids
     */
    public function prepare(array $field, array $ids, ?User $viewer): void
    {
        $target = $this->target($field);

        if ($target !== null) {
            $found = $ids === [] ? [] : $this->open($target, $viewer, false, linked: true)->whereKey(array_unique($ids))->get()->keyBy('id')->all();
            $this->prepared[$this->viewKey($field, $viewer)] = array_replace(array_fill_keys($ids, null), $found);
        }
    }

    /**
     * What somebody may link to, newest first.
     *
     * @param  array<string, mixed>  $field
     * @return array<int, string>
     */
    public function choices(array $field, ?User $viewer, bool $staff = false, ?string $search = null, int $limit = self::MAX_CHOICES): array
    {
        $target = $this->target($field);

        if ($target === null) {
            return [];
        }

        $column = $target->holdsRecords() ? 'label' : 'draft_title';

        return $this->open($target, $viewer, $staff)
            // ILIKE on PostgreSQL, whose LIKE minds capitals; MySQL's and SQLite's do not.
            ->when(filled($search), fn ($query) => $query->whereRaw("{$column} ".($query->getModel()->getConnection()->getDriverName() === 'pgsql' ? 'ILIKE' : 'LIKE')." ? ESCAPE '!'", ['%'.str_replace(['!', '%', '_'], ['!!', '!%', '!_'], (string) $search).'%']))
            ->orderByDesc('id')->limit($limit)->get()
            ->mapWithKeys(fn (Entry|AppRecord $item) => [$item->getKey() => $this->link($target, $item)['label']])
            ->all();
    }

    /**
     * Names of linked things for staff, also those in the bin.
     *
     * @param  array<string, mixed>  $field
     * @param  list<int>  $ids
     * @return array<int, string>
     */
    public function titles(array $field, array $ids): array
    {
        $target = $this->target($field);

        if ($target === null) {
            return [];
        }

        return $target->holdsRecords()
            ? AppRecord::query()->where('collection_id', $target->getKey())->whereKey($ids)->get()->mapWithKeys(fn (AppRecord $record) => [$record->getKey() => $record->setRelation('collection', $target)->name()])->all()
            : Entry::query()->withTrashed()->where('collection_id', $target->getKey())->whereKey($ids)->get()->mapWithKeys(fn (Entry $entry) => [$entry->getKey() => $this->title($entry)])->all();
    }

    /**
     * Every new link must go to something of the right collection that the
     * person may link to. Links already there are left alone.
     *
     * @param  list<array<string, mixed>>  $fields
     * @param  array<string, mixed>  $values
     * @param  array<string, mixed>  $previous
     * @param  array<string, list<int>>  $given  Links filled in by the page of a live entry, which this person could open. It need not be listed.
     *
     * @throws ValidationException
     */
    public function check(array $fields, array $values, array $previous, ?User $viewer, bool $staff = false, array $given = []): void
    {
        $errors = [];

        foreach ($fields as $field) {
            if ($field['type'] !== EntryFieldType::Relationship->value) {
                continue;
            }

            $new = array_diff((array) ($values[$field['key']] ?? []), (array) ($previous[$field['key']] ?? []));
            $target = $this->target($field);

            if ($target !== null && ! $target->holdsRecords() && ($vouched = array_intersect($new, $given[$field['key']] ?? [])) !== []) {
                $new = array_diff($new, Entry::query()->live()->where('collection_id', $target->getKey())->whereKey($vouched)->pluck('id')->all());
            }

            if ($new !== [] && ($target === null || $this->open($target, $viewer, $staff)->whereKey($new)->count() !== count($new))) {
                $errors["values.{$field['key']}"][] = __('This is no longer available. Choose again.');
            }
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    /**
     * Whether somebody has a record already that links to one of these
     * through a field that allows each person one.
     *
     * @param  array<string, mixed>  $field
     * @param  array<array-key, int>  $targets
     */
    public function taken(int $ownerId, ContentCollection $collection, array $field, array $targets, ?int $except = null): bool
    {
        return $field['once'] && $targets !== [] && CollectionLink::query()
            ->where('source_type', AppRecord::TYPE)->where('collection_id', $collection->getKey())->where('field_key', $field['key'])->whereIn('target_id', $targets)
            ->whereIn('source_id', AppRecord::query()->where('collection_id', $collection->getKey())->where('user_id', $ownerId)->when($except !== null, fn ($query) => $query->whereKeyNot($except))->select('id'))
            ->exists();
    }

    /**
     * Replace the stored links of one record or live entry.
     *
     * @param  array<string, mixed>  $values  Empty to remove them all.
     */
    public function write(string $sourceType, int $sourceId, ContentCollection $collection, array $values): void
    {
        // By ID, and only when there are any: on MySQL a delete that finds nothing locks
        // the end of the table, and two new records at once would then block each other.
        $old = CollectionLink::query()->where('source_type', $sourceType)->where('source_id', $sourceId)->pluck('id');
        $old->isEmpty() ?: CollectionLink::query()->whereKey($old)->delete();
        $rows = [];

        foreach ($collection->fields() as $field) {
            $target = $field['type'] === EntryFieldType::Relationship->value ? $this->target($field) : null;

            foreach ($target === null ? [] : array_values((array) ($values[$field['key']] ?? [])) as $position => $id) {
                $rows[] = [
                    'source_type' => $sourceType, 'source_id' => $sourceId, 'collection_id' => $collection->getKey(), 'field_key' => $field['key'],
                    'target_type' => $target->holdsRecords() ? AppRecord::TYPE : Entry::contentType(), 'target_id' => $id, 'position' => $position,
                ];
            }
        }

        if ($rows !== []) {
            CollectionLink::query()->insert($rows);
        }
    }

    /**
     * Records and live entries that link to something about to be deleted,
     * by what their field says should happen.
     *
     * @return array{clear: list<CollectionLink>, block: list<CollectionLink>, delete: list<CollectionLink>}
     */
    public function affected(string $targetType, int $targetId): array
    {
        $affected = ['clear' => [], 'block' => [], 'delete' => []];
        $links = CollectionLink::query()->where('target_type', $targetType)->where('target_id', $targetId)->orderBy('id')->get();
        $collections = ContentCollection::query()->with('schema')->whereKey($links->pluck('collection_id')->unique())->get()->keyBy('id');

        foreach ($links as $link) {
            $field = array_column($collections->get($link->collection_id)?->fields() ?? [], null, 'key')[$link->field_key] ?? null;
            $affected[$field['on_delete'] ?? 'clear'][] = $link;
        }

        return $affected;
    }

    /**
     * @throws ValidationException When a field says its target must stay.
     */
    public function assertFree(string $targetType, int $targetId): void
    {
        // No number: the person may not be allowed to know of them.
        if ($this->affected($targetType, $targetId)['block'] !== []) {
            throw ValidationException::withMessages(['record' => __('Something else still links to it. Remove that link first.')]);
        }
    }

    /**
     * What a person may see and link to in a collection.
     *
     * @param  bool  $linked  Something they may see links to it already, which is enough for an unlisted entry: anyone with its address may open it.
     * @return Builder<Entry>|Builder<AppRecord>
     */
    private function open(ContentCollection $target, ?User $viewer, bool $staff, bool $linked = false): Builder
    {
        if ($target->holdsRecords()) {
            $query = AppRecord::query();

            return $staff ? $query->where('collection_id', $target->getKey()) : $this->access->constrain($query, $target, $viewer);
        }

        $query = Entry::query()->where('collection_id', $target->getKey());

        if ($staff) {
            return $query;
        }

        $member = AccessRules::member($viewer);

        return $query->where(fn (Builder $any) => $any
            ->whereIn('id', Entry::query()->listed()->select('entries.id'))
            ->when($linked, fn (Builder $q) => $q->orWhereIn('id', Entry::query()->live()->where('published_visibility', ContentVisibility::Unlisted->value)->whereDoesntHave('plans')->select('entries.id')))
            ->when($member !== null, fn (Builder $q) => $q->orWhere('author_id', $member?->getKey())));
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function viewKey(array $field, ?User $viewer): string
    {
        return $field['target'].':'.($viewer?->getKey() ?? 'guest');
    }

    /**
     * @return array{label: string, url: string|null}
     */
    private function link(ContentCollection $collection, Entry|AppRecord $item): array
    {
        return $item instanceof Entry ? $this->entry($collection, $item) : ['label' => $item->setRelation('collection', $collection)->name(), 'url' => null];
    }

    /**
     * @return array{label: string, url: string|null}
     */
    private function entry(ContentCollection $collection, Entry $entry): array
    {
        $path = $entry->isLive() && Features::module('collections') ? $collection->entryPath($entry->published_slug) : null;

        return ['label' => $this->title($entry), 'url' => $path === null ? null : '/'.$path];
    }

    private function title(Entry $entry): string
    {
        return (string) ($entry->isLive() ? $entry->published_title : $entry->draft_title);
    }
}
