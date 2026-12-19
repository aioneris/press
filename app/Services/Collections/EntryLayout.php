<?php

namespace App\Services\Collections;

use App\Models\ContentCollection;

/**
 * The blocks an entry's page is made of: the collection's published layout,
 * or a plain one that shows every public field.
 */
class EntryLayout
{
    /**
     * @return list<array<string, mixed>>
     */
    public function blocks(ContentCollection $collection): array
    {
        $blocks = $collection->layout?->publishedVersion?->get('blocks');

        return is_array($blocks) && $blocks !== [] ? array_values($blocks) : $this->starter();
    }

    /**
     * Also what a new layout starts from.
     *
     * @return list<array<string, mixed>>
     */
    public function starter(): array
    {
        return [
            ['id' => 'entry-path', 'type' => 'breadcrumbs', 'data' => [], 'settings' => ['padding' => 'sm']],
            ['id' => 'entry-content', 'type' => 'entry_fields', 'data' => ['variant' => 'content', 'field_keys' => ['image', 'summary']], 'settings' => ['padding' => 'sm']],
            ['id' => 'entry-details', 'type' => 'entry_fields', 'data' => ['variant' => 'details', 'field_keys' => []], 'settings' => ['padding' => 'sm']],
        ];
    }
}
