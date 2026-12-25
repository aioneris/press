<?php

namespace App\Blocks\Types;

use App\Blocks\BlockType;

/**
 * Shows a reusable section's published blocks. Publishing the section
 * updates every page using it. Only at the top level of a page, since the
 * section may itself contain columns.
 */
class ReusableSectionBlock extends BlockType
{
    public function type(): string
    {
        return 'reusable_section';
    }

    public function name(): string
    {
        return 'Reusable section';
    }

    public function description(): string
    {
        return 'Blocks made once under Publish › Reusable sections and kept the same on every page.';
    }

    public function icon(): string
    {
        return 'heroicon-o-square-2-stack';
    }

    public function controls(): array
    {
        return ['visibility'];
    }

    public function rendersElement(): bool
    {
        return false;
    }

    public function topLevelOnly(): bool
    {
        return true;
    }

    public function defaults(): array
    {
        return ['section_id' => null];
    }

    public function rules(): array
    {
        return ['section_id' => ['required', 'integer', 'min:1']];
    }
}
