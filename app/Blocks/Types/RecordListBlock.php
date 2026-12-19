<?php

namespace App\Blocks\Types;

use App\Blocks\BlockControls;
use App\Blocks\BlockType;
use App\Services\Collections\EntryFields;
use App\Services\Collections\EntryQuery;
use Illuminate\Validation\Rule;

/**
 * Records somebody may see, or the entries they submitted. Everyone sees
 * their own list: the collection's access rules choose what is in it.
 */
class RecordListBlock extends BlockType
{
    public function type(): string
    {
        return 'record_list';
    }

    public function name(): string
    {
        return 'App list';
    }

    public function description(): string
    {
        return 'What a member may see of a collection, such as their own applications.';
    }

    public function icon(): string
    {
        return 'heroicon-o-table-cells';
    }

    public function variants(): array
    {
        return ['cards', 'table'];
    }

    public function controls(): array
    {
        return ['anchor', 'background', 'text_color', 'padding', 'width', 'visibility'];
    }

    public function defaults(): array
    {
        return [
            'variant' => 'cards', 'heading' => null, 'intro' => null, 'collection' => null, 'scope' => 'mine', 'linked' => false,
            'field_keys' => [], 'show_status' => true, 'show_date' => true, 'status' => null, 'status_filter' => false,
            'search' => false, 'filter_keys' => [], 'sort_choice' => false, 'sort' => 'newest', 'count' => 12, 'paginate' => true,
            'detail_url' => null, 'empty_text' => null,
        ];
    }

    public function rules(): array
    {
        return [
            'variant' => ['required', Rule::in($this->variants())],
            'heading' => ['nullable', 'string', 'max:160'],
            'intro' => ['nullable', 'string', 'max:500'],
            'collection' => ['required', 'string', 'regex:'.EntryFields::KEY_PATTERN],
            // "all" is everything the access rules let the person see.
            'scope' => ['required', Rule::in(['mine', 'all'])],
            'linked' => ['boolean'],
            'field_keys' => ['present', 'array', 'list', 'max:8'],
            'field_keys.*' => ['string', 'distinct', 'regex:'.EntryFields::KEY_PATTERN],
            'show_status' => ['boolean'],
            'show_date' => ['boolean'],
            'status' => ['nullable', 'string', 'regex:'.EntryFields::KEY_PATTERN],
            'status_filter' => ['boolean'],
            'search' => ['boolean'],
            'filter_keys' => ['present', 'array', 'list', 'max:8'],
            'filter_keys.*' => ['string', 'distinct', 'regex:'.EntryFields::KEY_PATTERN],
            'sort_choice' => ['boolean'],
            'sort' => ['required', 'string', 'regex:/^(?:newest|oldest|[a-z][a-z0-9_]{0,39}:(?:asc|desc))$/'],
            'count' => ['required', 'integer', 'min:1', 'max:'.EntryQuery::MAX_PER_PAGE],
            'paginate' => ['boolean'],
            'detail_url' => ['nullable', 'string', 'max:500', 'regex:'.BlockControls::PAGE_PATTERN],
            'empty_text' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function plainText(array $data): string
    {
        return trim(($data['heading'] ?? '').' '.($data['intro'] ?? ''));
    }
}
