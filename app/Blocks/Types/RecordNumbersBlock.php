<?php

namespace App\Blocks\Types;

use App\Blocks\BlockType;
use App\Services\Apps\RecordTotals;
use App\Services\Collections\EntryFields;
use Illuminate\Validation\Rule;

/**
 * Totals of records, such as "New this month: 12". Each person's numbers
 * count only what they may see.
 */
class RecordNumbersBlock extends BlockType
{
    public function type(): string
    {
        return 'record_numbers';
    }

    public function name(): string
    {
        return 'App numbers';
    }

    public function description(): string
    {
        return 'Totals from a collection that update themselves, such as new applications this month.';
    }

    public function icon(): string
    {
        return 'heroicon-o-calculator';
    }

    public function controls(): array
    {
        return ['anchor', 'background', 'text_color', 'padding', 'width', 'visibility'];
    }

    public function defaults(): array
    {
        return ['heading' => null, 'intro' => null, 'collection' => null, 'scope' => 'all', 'linked' => false, 'items' => []];
    }

    public function rules(): array
    {
        return [
            'heading' => ['nullable', 'string', 'max:160'],
            'intro' => ['nullable', 'string', 'max:500'],
            'collection' => ['required', 'string', 'regex:'.EntryFields::KEY_PATTERN],
            'scope' => ['required', Rule::in(['mine', 'all'])],
            'linked' => ['boolean'],
            'items' => ['required', 'array', 'list', 'min:1', 'max:8'],
            'items.*' => ['array:label,measure,field,status,period,date'],
            'items.*.label' => ['required', 'string', 'max:80'],
            'items.*.measure' => ['required', Rule::in(RecordTotals::MEASURES)],
            'items.*.field' => ['nullable', 'required_unless:items.*.measure,count', 'string', 'regex:'.EntryFields::KEY_PATTERN],
            'items.*.status' => ['nullable', 'string', 'regex:'.EntryFields::KEY_PATTERN],
            'items.*.period' => ['nullable', Rule::in(RecordTotals::PERIODS)],
            'items.*.date' => ['nullable', 'string', 'regex:/^(?:_made|[a-z][a-z0-9_]{0,39})$/'],
        ];
    }

    public function plainText(array $data): string
    {
        return trim(($data['heading'] ?? '').' '.($data['intro'] ?? ''));
    }
}
