<?php

namespace App\Blocks\Types;

use App\Blocks\BlockType;

/**
 * The way back up from the current page: the published pages above it, then
 * the page itself. Pages the public cannot open are left out.
 */
class BreadcrumbsBlock extends BlockType
{
    public function type(): string
    {
        return 'breadcrumbs';
    }

    public function name(): string
    {
        return 'Breadcrumbs';
    }

    public function description(): string
    {
        return 'Links to the pages above this one, such as Home › Properties › Sea View.';
    }

    public function icon(): string
    {
        return 'heroicon-o-chevron-double-right';
    }

    public function controls(): array
    {
        return ['anchor', 'background', 'text_color', 'padding', 'width', 'visibility'];
    }

    public function defaults(): array
    {
        return ['home_label' => null];
    }

    public function rules(): array
    {
        return ['home_label' => ['nullable', 'string', 'max:60']];
    }
}
