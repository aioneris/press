<?php

namespace App\Services\Collections;

use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\EntryValue;
use App\Services\Search\DatabaseSearch;
use App\Support\Features;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The one way to read published entries. Takes a collection, field keys
 * and a fixed set of comparisons, never SQL or column names. Only live,
 * public entries that are not locked to a plan are ever counted or
 * returned, and only public fields can be filtered or sorted by.
 *
 * Filters are ['field' => ['is' => value]] or ['min' => .., 'max' => ..],
 * with money in whole units ("250000"), as people type it. Anything that
 * does not fit its field is ignored.
 */
class EntryQuery
{
    public const MAX_PER_PAGE = 48;

    public const SORTS = ['newest', 'oldest', 'title'];

    public function __construct(private readonly FieldFilters $filters) {}

    /**
     * @param  array{search?: string|null, filters?: array<string, array<string, mixed>>, sort?: string|null, except?: int|null}  $options
     * @return LengthAwarePaginator<int, Entry>
     */
    public function paginate(ContentCollection $collection, array $options = [], int $perPage = 12, int $page = 1): LengthAwarePaginator
    {
        $perPage = max(1, min(self::MAX_PER_PAGE, $perPage));

        if (! Features::module('collections')) {
            return new LengthAwarePaginator([], 0, $perPage, 1);
        }

        $query = $this->build($collection, $options);
        $total = (clone $query)->count();
        $page = max(1, min($page, (int) ceil($total / $perPage)));

        $this->sort($query, $collection, (string) ($options['sort'] ?? 'newest'));

        $entries = $query->with('publishedVersion')->forPage($page, $perPage)->get()
            ->each(fn (Entry $entry) => $entry->setRelation('collection', $collection));

        return new LengthAwarePaginator($entries, $total, $perPage, $page);
    }

    /**
     * Sort choices a collection offers: the built-in ones, and each
     * sortable field in both directions.
     *
     * @return array<string, string>
     */
    public function sorts(ContentCollection $collection): array
    {
        return ['newest' => __('Newest first'), 'oldest' => __('Oldest first'), 'title' => __('Name, A to Z'), ...$this->filters->sorts($collection->publicFields())];
    }

    /**
     * @param  array<string, mixed>  $options
     * @return Builder<Entry>
     */
    private function build(ContentCollection $collection, array $options): Builder
    {
        $query = Entry::query()->listed()->where('entries.collection_id', $collection->getKey())
            ->when($options['except'] ?? null, fn (Builder $q, int $id) => $q->whereKeyNot($id));

        $this->filters->search($query, DatabaseSearch::words((string) ($options['search'] ?? '')));

        $fields = $collection->publicFields();

        foreach ($options['filters'] ?? [] as $key => $filter) {
            $field = $fields[$key] ?? null;

            if ($field !== null && $field['filterable'] && is_array($filter)) {
                $this->filters->filter($query, EntryValue::class, 'entry_id', $collection, $field, $filter);
            }
        }

        return $query;
    }

    /**
     * Entries without a value come last, whichever way the list is sorted,
     * and ties go by ID so pages never repeat or lose an entry.
     *
     * @param  Builder<Entry>  $query
     */
    private function sort(Builder $query, ContentCollection $collection, string $sort): void
    {
        [$key, $direction] = [...explode(':', $sort, 2), 'asc'];
        $field = $collection->publicFields()[$key] ?? null;

        if ($field !== null && $field['sortable']) {
            $this->filters->sort($query, 'entry_values', 'entry_id', $field, $direction);
        } elseif ($sort === 'title') {
            $query->orderBy('entries.published_title');
        } else {
            $query->orderBy('entries.first_published_at', $sort === 'oldest' ? 'asc' : 'desc');
        }

        $query->orderBy('entries.id', $sort === 'newest' ? 'desc' : 'asc');
    }
}
