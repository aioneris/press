<?php

namespace App\Services\Collections;

use App\Models\ContentCollection;
use App\Models\ContentVersion;
use App\Models\Entry;
use App\Models\EntryValue;
use App\Services\Apps\Relationships;
use App\Services\Search\SearchIndex;
use Illuminate\Support\Facades\DB;

/**
 * Keeps what lists read (entry_values, and the title and search text on the
 * entry) in step with each entry's live version. Runs inside the publishing
 * transaction, so a list never shows half a change.
 */
class EntryIndex
{
    public function __construct(
        private readonly EntryFields $fields,
        private readonly Relationships $relationships,
    ) {}

    /**
     * @return array{published_title: string|null, search_text: string|null}
     */
    public function columns(Entry $entry, ?ContentVersion $version): array
    {
        if ($version === null) {
            return ['published_title' => null, 'search_text' => null];
        }

        $text = implode(' ', array_filter([$version->get('title'), $version->get('excerpt'), $this->searchText($entry->collection, $version)]));

        return [
            'published_title' => mb_substr((string) $version->get('title'), 0, 255),
            'search_text' => mb_strtolower($text),
        ];
    }

    public function write(Entry $entry, ?ContentVersion $version): void
    {
        // By ID, and only when there are any: see Relationships::write().
        $old = EntryValue::query()->where('entry_id', $entry->getKey())->pluck('id');
        $old->isEmpty() ?: EntryValue::query()->whereKey($old)->delete();

        $this->relationships->write(Entry::contentType(), $entry->getKey(), $entry->collection, (array) $version?->get('values', []));

        if ($version === null) {
            return;
        }

        $definitions = $entry->collection->fields();
        $values = $this->fields->resolve($definitions, (array) $version->get('values', []));
        $rows = [];

        foreach ($definitions as $field) {
            if (! $field['filterable'] && ! $field['sortable']) {
                continue;
            }

            if ($index = $this->fields->indexValue($field, $values[$field['key']])) {
                $rows[] = [
                    'entry_id' => $entry->getKey(),
                    'collection_id' => $entry->collection_id,
                    'field_key' => $field['key'],
                    'string_value' => null, 'number_value' => null, 'date_value' => null,
                    $index['column'] => $index['value'],
                ];
            }
        }

        if ($rows !== []) {
            EntryValue::query()->insert($rows);
        }
    }

    /**
     * The searchable words of one version's public fields.
     */
    public function searchText(ContentCollection $collection, ContentVersion $version): string
    {
        $definitions = $collection->fields();

        return $this->fields->searchText($definitions, $this->fields->resolve($definitions, (array) $version->get('values', [])));
    }

    /**
     * Rebuild every live entry of a collection after its fields or address
     * changed. Goes in ID order and may be stopped: pass the last ID done
     * to carry on from there.
     *
     * @param  callable(int): void|null  $done  Told the ID of each entry finished.
     */
    public function rebuild(ContentCollection $collection, int $afterId = 0, ?callable $done = null): int
    {
        $count = 0;

        Entry::query()->live()->where('collection_id', $collection->getKey())->where('id', '>', $afterId)
            ->with('publishedVersion')
            ->lazyById(200)
            ->each(function (Entry $entry) use ($collection, $done, &$count): void {
                $entry->setRelation('collection', $collection);

                DB::transaction(function () use ($entry): void {
                    // Not a content change: the editor's lock and "last edited" stay as they are.
                    Entry::query()->whereKey($entry->getKey())->toBase()->update($this->columns($entry, $entry->publishedVersion));
                    $this->write($entry, $entry->publishedVersion);
                });

                app(SearchIndex::class)->sync($entry);
                $count++;
                $done === null ?: $done($entry->getKey());
            });

        return $count;
    }
}
