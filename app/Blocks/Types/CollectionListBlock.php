<?php

namespace App\Blocks\Types;

use App\Blocks\BlockType;
use App\Services\Collections\EntryFields;
use App\Services\Collections\EntryQuery;
use Illuminate\Validation\Rule;

/**
 * Published entries of a collection as cards or rows, with optional search,
 * filters, sorting and paging. Only live, public entries are shown, and
 * nothing while collections are turned off.
 */
class CollectionListBlock extends BlockType
{
    public function type(): string
    {
        return 'collection_list';
    }

    public function name(): string
    {
        return 'Collection list';
    }

    public function description(): string
    {
        return 'Entries of a collection, such as properties or jobs, with search and filters.';
    }

    public function icon(): string
    {
        return 'heroicon-o-rectangle-stack';
    }

    public function variants(): array
    {
        return ['grid', 'list'];
    }

    public function controls(): array
    {
        return ['anchor', 'background', 'text_color', 'padding', 'width', 'visibility'];
    }

    public function defaults(): array
    {
        return [
            'variant' => 'grid', 'heading' => null, 'intro' => null, 'collection' => null, 'field_keys' => [],
            'show_image' => true, 'show_summary' => true, 'columns' => 3, 'count' => 12, 'sort' => 'newest',
            'search' => false, 'filter_keys' => [], 'sort_choice' => false, 'paginate' => false, 'empty_text' => null,
        ];
    }

    public function rules(): array
    {
        return [
            'variant' => ['required', Rule::in($this->variants())],
            'heading' => ['nullable', 'string', 'max:160'],
            'intro' => ['nullable', 'string', 'max:500'],
            // The collection's permanent key, so the block works on another website after an import.
            'collection' => ['required', 'string', 'regex:'.EntryFields::KEY_PATTERN],
            'field_keys' => ['present', 'array', 'list', 'max:8'],
            'field_keys.*' => ['string', 'distinct', 'regex:'.EntryFields::KEY_PATTERN],
            'show_image' => ['boolean'],
            'show_summary' => ['boolean'],
            'columns' => ['required', 'integer', Rule::in([2, 3, 4])],
            'count' => ['required', 'integer', 'min:1', 'max:'.EntryQuery::MAX_PER_PAGE],
            'sort' => ['required', 'string', 'regex:/^(?:newest|oldest|title|[a-z][a-z0-9_]{0,39}:(?:asc|desc))$/'],
            'search' => ['boolean'],
            'filter_keys' => ['present', 'array', 'list', 'max:8'],
            'filter_keys.*' => ['string', 'distinct', 'regex:'.EntryFields::KEY_PATTERN],
            'sort_choice' => ['boolean'],
            'paginate' => ['boolean'],
            'empty_text' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function plainText(array $data): string
    {
        return trim(($data['heading'] ?? '').' '.($data['intro'] ?? ''));
    }
}
