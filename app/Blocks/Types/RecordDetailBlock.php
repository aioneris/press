<?php

namespace App\Blocks\Types;

use App\Blocks\BlockType;
use App\Services\Collections\EntryFields;

/**
 * The item somebody opened from an app list, with what they may do to it:
 * change it, move it to another status, or delete it. Shows nothing until
 * an item is opened.
 */
class RecordDetailBlock extends BlockType
{
    public function type(): string
    {
        return 'record_detail';
    }

    public function name(): string
    {
        return 'App item';
    }

    public function description(): string
    {
        return 'One item opened from an app list, with its status, details and buttons.';
    }

    public function icon(): string
    {
        return 'heroicon-o-document-magnifying-glass';
    }

    public function controls(): array
    {
        return ['anchor', 'background', 'text_color', 'padding', 'width', 'visibility'];
    }

    public function defaults(): array
    {
        return ['heading' => null, 'collection' => null, 'field_keys' => [], 'allow_edit' => true, 'allow_delete' => true];
    }

    public function rules(): array
    {
        return [
            'heading' => ['nullable', 'string', 'max:160'],
            'collection' => ['required', 'string', 'regex:'.EntryFields::KEY_PATTERN],
            'field_keys' => ['present', 'array', 'list', 'max:50'],
            'field_keys.*' => ['string', 'distinct', 'regex:'.EntryFields::KEY_PATTERN],
            'allow_edit' => ['boolean'],
            'allow_delete' => ['boolean'],
        ];
    }
}
