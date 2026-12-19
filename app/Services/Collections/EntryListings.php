<?php

namespace App\Services\Collections;

use App\Enums\EntryFieldType;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Services\Website\PublicMedia;
use App\Support\Features;
use Illuminate\Http\Request;

/**
 * Data for the Collection list block: one page of entries, and the search,
 * filter, sort and paging controls the editor turned on.
 *
 * Each list on a page reads its own query parameters, named after its HTML
 * ID or block ID ("homes_q", "homes_page"), so two lists never mix.
 */
class EntryListings
{
    public function __construct(
        private readonly EntryQuery $entries,
        private readonly EntryFields $fields,
        private readonly PublicMedia $media,
    ) {}

    /**
     * @param  array<string, mixed>  $data  The block's validated data.
     * @return array<string, mixed>|null
     */
    public function forBlock(array $data, string $listId, ?EntryContext $current, Request $request): ?array
    {
        $collection = Features::module('collections')
            ? ContentCollection::query()->with('schema')->where('key', $data['collection'])->first()
            : null;

        if ($collection === null) {
            return null;
        }

        $prefix = str_replace('-', '_', $listId).'_';
        $input = fn (string $name): ?string => is_string($value = $request->query($prefix.$name)) && trim($value) !== '' ? mb_substr(trim($value), 0, 100) : null;

        $search = $data['search'] ? $input('q') : null;
        $filters = $this->filters($collection, $data['filter_keys'], $prefix, $input);
        $sorts = $data['sort_choice'] ? $this->entries->sorts($collection) : [];
        $sort = isset($sorts[$input('sort') ?? '']) ? $input('sort') : $data['sort'];

        $active = [];

        foreach ($filters as $filter) {
            $active[$filter['key']] = array_filter(['is' => $filter['value'], 'min' => $filter['min'], 'max' => $filter['max']], fn ($value) => $value !== null);
        }

        $page = $this->entries->paginate($collection, [
            'search' => $search,
            'filters' => $active,
            'sort' => $sort,
            // "More like this" on an entry's own page leaves that entry out.
            'except' => $current?->collection->is($collection) ? $current->entry->getKey() : null,
        ], (int) $data['count'], $data['paginate'] ? (int) ($input('page') ?? 1) : 1);

        $filtered = $search !== null || array_filter($active) !== [];

        // An empty list says so where people are browsing; on an entry's page it just goes away.
        if ($page->total() === 0 && ! $filtered && $current !== null) {
            return null;
        }

        return [
            'variant' => $data['variant'],
            'heading' => $data['heading'],
            'intro' => $data['intro'],
            'columns' => $data['columns'],
            'entries' => $this->cards($collection, $page->items(), $data),
            'empty_text' => $filtered ? __('Nothing matches. Try fewer filters or other words.') : ($data['empty_text'] ?: __('Nothing here yet.')),
            'total' => $page->total(),
            'filtered' => $filtered,
            'param' => $prefix,
            'controls' => [
                'search' => $data['search'] ? ['value' => $search ?? ''] : null,
                'filters' => $filters,
                'sort' => $sorts === [] ? null : ['value' => $sort, 'options' => array_map(fn (string $value, string $label) => ['value' => $value, 'label' => $label], array_keys($sorts), $sorts)],
            ],
            'pages' => $data['paginate'] && $page->lastPage() > 1 ? ['current' => $page->currentPage(), 'last' => $page->lastPage()] : null,
        ];
    }

    /**
     * Filter controls for fields that allow it, with what was chosen.
     *
     * @param  list<string>  $keys
     * @param  callable(string): (string|null)  $input
     * @return list<array<string, mixed>>
     */
    public function filters(ContentCollection $collection, array $keys, string $prefix, callable $input): array
    {
        $fields = $collection->publicFields();
        $filters = [];

        foreach ($keys as $key) {
            $field = $fields[$key] ?? null;

            if ($field === null || ! $field['filterable']) {
                continue;
            }

            $type = EntryFieldType::from($field['type']);
            $control = match ($type) {
                EntryFieldType::Choice, EntryFieldType::Boolean => 'select',
                EntryFieldType::Date, EntryFieldType::DateTime => 'date_range',
                default => 'number_range',
            };
            $options = match ($type) {
                EntryFieldType::Choice => $field['options'],
                EntryFieldType::Boolean => [['value' => 'yes', 'label' => __('Yes')], ['value' => 'no', 'label' => __('No')]],
                default => [],
            };
            $value = $control === 'select' ? $input($key) : null;

            $filters[] = [
                'key' => $key,
                'label' => $field['type'] === EntryFieldType::Money->value ? "{$field['label']} ({$field['currency']})" : $field['label'],
                'control' => $control,
                'options' => $options,
                'value' => in_array($value, array_column($options, 'value'), true) ? $value : null,
                'min' => $control === 'select' ? null : $input("{$key}_min"),
                'max' => $control === 'select' ? null : $input("{$key}_max"),
            ];
        }

        return $filters;
    }

    /**
     * @param  array<array-key, Entry>  $entries
     * @param  array<string, mixed>  $data
     * @return list<array<string, mixed>>
     */
    private function cards(ContentCollection $collection, array $entries, array $data): array
    {
        $fields = array_intersect_key($collection->publicFields(), array_flip($data['field_keys']));
        $fields = array_values(array_filter(array_replace(array_flip($data['field_keys']), $fields), is_array(...)));
        $this->media->load(array_map(fn (Entry $entry) => $entry->publishedVersion?->get('featured_image_id'), $entries));

        return array_map(function (Entry $entry) use ($collection, $fields, $data): array {
            $version = $entry->publishedVersion;
            $values = $this->fields->resolve($fields, (array) $version?->get('values', []));
            $path = $collection->entryPath($entry->published_slug);

            return [
                'id' => $entry->getKey(),
                'title' => (string) $version?->get('title'),
                'url' => $path === null ? null : '/'.$path,
                'summary' => $data['show_summary'] ? $version?->get('excerpt') : null,
                'image' => $data['show_image'] ? $this->media->image($version?->get('featured_image_id')) : null,
                'fields' => array_values(array_filter(array_map(fn (array $field) => $this->fields->present($field, $values[$field['key']]), $fields))),
            ];
        }, array_values($entries));
    }
}
