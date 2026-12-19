<?php

namespace App\Blocks\Types;

use App\Blocks\BlockType;
use App\Services\Collections\EntryFields;
use Illuminate\Validation\Rule;

/**
 * The fields of the entry whose page is being shown. Used in a collection's
 * entry page layout; shows nothing anywhere else.
 */
class EntryFieldsBlock extends BlockType
{
    public function type(): string
    {
        return 'entry_fields';
    }

    public function name(): string
    {
        return 'Entry details';
    }

    public function description(): string
    {
        return 'Fields of the entry being viewed. For a collection\'s entry page only.';
    }

    public function icon(): string
    {
        return 'heroicon-o-list-bullet';
    }

    public function variants(): array
    {
        return ['details', 'content'];
    }

    public function controls(): array
    {
        return ['anchor', 'background', 'text_color', 'padding', 'width', 'visibility'];
    }

    public function defaults(): array
    {
        return ['variant' => 'details', 'heading' => null, 'field_keys' => []];
    }

    public function rules(): array
    {
        return [
            'variant' => ['required', Rule::in($this->variants())],
            'heading' => ['nullable', 'string', 'max:160'],
            // Empty: every public field. "image" and "summary" are the entry's own.
            'field_keys' => ['present', 'array', 'list', 'max:'.EntryFields::MAX_FIELDS],
            'field_keys.*' => ['string', 'distinct', 'regex:'.EntryFields::KEY_PATTERN],
        ];
    }

    public function plainText(array $data): string
    {
        return trim((string) ($data['heading'] ?? ''));
    }
}
