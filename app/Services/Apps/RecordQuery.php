<?php

namespace App\Services\Apps;

use App\Models\AppRecord;
use App\Models\AppRecordValue;
use App\Models\CollectionLink;
use App\Models\ContentCollection;
use App\Models\User;
use App\Services\Collections\EntryQuery;
use App\Services\Collections\FieldFilters;
use App\Services\Search\DatabaseSearch;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * The one way the website reads records. Access rules are part of the
 * query, so counts, search and paging only ever know what the person may
 * see. Fields shown to some people only cannot be searched, filtered or
 * sorted by (EntryFields::define()).
 */
class RecordQuery
{
    public function __construct(
        private readonly AccessRules $access,
        private readonly FieldFilters $filters,
    ) {}

    /**
     * @param  array{mine?: bool, status?: string|null, search?: string|null, filters?: array<string, array<string, mixed>>, sort?: string|null, linked?: array{type: string, id: int}|null}  $options
     * @return LengthAwarePaginator<int, AppRecord>
     */
    public function paginate(ContentCollection $collection, ?User $viewer, array $options = [], int $perPage = 12, int $page = 1): LengthAwarePaginator
    {
        $perPage = max(1, min(EntryQuery::MAX_PER_PAGE, $perPage));
        $query = $this->build($collection, $viewer, $options);
        $total = (clone $query)->count();
        $page = max(1, min($page, (int) ceil($total / $perPage)));
        $this->sort($query, $collection->publicFields(), (string) ($options['sort'] ?? 'newest'));

        $records = $query->forPage($page, $perPage)->get()->each(fn (AppRecord $record) => $record->setRelation('collection', $collection));

        return new LengthAwarePaginator($records, $total, $perPage, $page);
    }

    /**
     * Every record the options ask for and the person may see. Lists and
     * totals (RecordTotals) both start here, so they always agree.
     *
     * @param  array<string, mixed>  $options  As for paginate().
     * @return Builder<AppRecord>
     */
    public function build(ContentCollection $collection, ?User $viewer, array $options = []): Builder
    {
        $query = $this->access->constrain(AppRecord::query(), $collection, $viewer);
        $fields = $collection->publicFields();

        if ($options['mine'] ?? false) {
            $member = AccessRules::member($viewer);
            $member === null ? $query->whereRaw('1 = 0') : $query->where('app_records.user_id', $member->getKey());
        }

        if (filled($options['status'] ?? null)) {
            $query->where('app_records.status', $options['status']);
        }

        if (is_array($options['linked'] ?? null)) {
            $query->whereIn('app_records.id', CollectionLink::query()->select('source_id')->where('source_type', AppRecord::TYPE)
                ->where('target_type', $options['linked']['type'])->where('target_id', $options['linked']['id']));
        }

        $this->filters->search($query, DatabaseSearch::words((string) ($options['search'] ?? '')));

        foreach ($options['filters'] ?? [] as $key => $filter) {
            if ($fields[$key]['filterable'] ?? false) {
                $this->filters->filter($query, AppRecordValue::class, 'record_id', $collection, $fields[$key], $filter);
            }
        }

        return $query;
    }

    /**
     * One record the person may see, or null. The same answer for a record
     * that does not exist and one that is not theirs.
     */
    public function find(ContentCollection $collection, ?User $viewer, int $id): ?AppRecord
    {
        return $this->access->constrain(AppRecord::query()->whereKey($id), $collection, $viewer)->first()?->setRelation('collection', $collection);
    }

    /**
     * @return array<string, string>
     */
    public function sorts(ContentCollection $collection): array
    {
        return ['newest' => __('Newest first'), 'oldest' => __('Oldest first'), ...$this->filters->sorts($collection->publicFields())];
    }

    /**
     * @param  Builder<AppRecord>  $query
     * @param  array<string, array<string, mixed>>  $fields
     */
    private function sort(Builder $query, array $fields, string $sort): void
    {
        [$key, $direction] = [...explode(':', $sort, 2), 'asc'];

        if ($fields[$key]['sortable'] ?? false) {
            $this->filters->sort($query, 'app_record_values', 'record_id', $fields[$key], $direction);
        }

        // IDs follow the order records were made in, and never tie.
        $query->orderBy('app_records.id', $sort === 'oldest' ? 'asc' : 'desc');
    }
}
