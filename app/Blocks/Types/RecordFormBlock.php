<?php

namespace App\Blocks\Types;

use App\Blocks\BlockControls;
use App\Blocks\BlockType;
use App\Services\Collections\EntryFields;

/**
 * A form that adds something to a collection: an application, a booking,
 * or a job an employer wants advertised. The collection's access rules say
 * who sees it. On an entry's own page, the form is about that entry.
 */
class RecordFormBlock extends BlockType
{
    public function type(): string
    {
        return 'record_form';
    }

    public function name(): string
    {
        return 'App form';
    }

    public function description(): string
    {
        return 'Lets members add to a collection, such as an application or a job.';
    }

    public function icon(): string
    {
        return 'heroicon-o-pencil-square';
    }

    public function controls(): array
    {
        return ['anchor', 'background', 'text_color', 'padding', 'width', 'visibility'];
    }

    public function defaults(): array
    {
        return ['heading' => null, 'intro' => null, 'collection' => null, 'field_keys' => [], 'submit_label' => null, 'success_message' => null, 'next_url' => null];
    }

    public function rules(): array
    {
        return [
            'heading' => ['nullable', 'string', 'max:160'],
            'intro' => ['nullable', 'string', 'max:500'],
            'collection' => ['required', 'string', 'regex:'.EntryFields::KEY_PATTERN],
            'field_keys' => ['present', 'array', 'list', 'max:50'],
            'field_keys.*' => ['string', 'distinct', 'regex:'.EntryFields::KEY_PATTERN],
            'submit_label' => ['nullable', 'string', 'max:60'],
            'success_message' => ['nullable', 'string', 'max:500'],
            'next_url' => ['nullable', 'string', 'max:500', 'regex:'.BlockControls::PAGE_PATTERN],
        ];
    }

    public function plainText(array $data): string
    {
        return trim(($data['heading'] ?? '').' '.($data['intro'] ?? ''));
    }
}
