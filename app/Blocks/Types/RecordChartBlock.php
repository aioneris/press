<?php

namespace App\Blocks\Types;

use App\Blocks\BlockType;
use App\Services\Apps\RecordTotals;
use App\Services\Collections\EntryFields;
use Illuminate\Validation\Rule;

/**
 * Records counted or added up for each status, choice or stretch of time,
 * as a chart or a table. Each person's chart holds only what they may see.
 */
class RecordChartBlock extends BlockType
{
    public function type(): string
    {
        return 'record_chart';
    }

    public function name(): string
    {
        return 'App chart';
    }

    public function description(): string
    {
        return 'A chart or table of a collection, such as applications for each month or status.';
    }

    public function icon(): string
    {
        return 'heroicon-o-chart-bar';
    }

    public function variants(): array
    {
        return ['bars', 'line', 'table'];
    }

    public function controls(): array
    {
        return ['anchor', 'background', 'text_color', 'padding', 'width', 'visibility'];
    }

    public function defaults(): array
    {
        return [
            'variant' => 'bars', 'heading' => null, 'intro' => null, 'collection' => null, 'scope' => 'all', 'linked' => false,
            'measure' => 'count', 'field' => null, 'status' => null, 'group' => RecordTotals::MADE, 'unit' => 'month', 'steps' => 12, 'direction' => 'past',
            'download' => false, 'empty_text' => null,
        ];
    }

    public function rules(): array
    {
        return [
            'variant' => ['required', Rule::in($this->variants())],
            'heading' => ['nullable', 'string', 'max:160'],
            'intro' => ['nullable', 'string', 'max:500'],
            'collection' => ['required', 'string', 'regex:'.EntryFields::KEY_PATTERN],
            'scope' => ['required', Rule::in(['mine', 'all'])],
            'linked' => ['boolean'],
            'measure' => ['required', Rule::in(RecordTotals::MEASURES)],
            'field' => ['nullable', 'required_unless:measure,count', 'string', 'regex:'.EntryFields::KEY_PATTERN],
            'status' => ['nullable', 'string', 'regex:'.EntryFields::KEY_PATTERN],
            'group' => ['required', 'string', 'regex:/^(?:_status|_made|[a-z][a-z0-9_]{0,39})$/'],
            'unit' => ['required', Rule::in(RecordTotals::UNITS)],
            'steps' => ['required', 'integer', 'min:2', 'max:'.RecordTotals::MAX_STEPS],
            // Coming: for dates ahead, such as bookings.
            'direction' => ['required', Rule::in(['past', 'coming'])],
            'download' => ['boolean'],
            'empty_text' => ['nullable', 'string', 'max:200'],
        ];
    }

    public function plainText(array $data): string
    {
        return trim(($data['heading'] ?? '').' '.($data['intro'] ?? ''));
    }
}
