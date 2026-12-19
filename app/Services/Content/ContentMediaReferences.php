<?php

namespace App\Services\Content;

use App\Blocks\BlockRegistry;
use App\Models\ContentCollection;
use App\Models\ContentVersion;
use App\Models\MediaReference;
use App\Services\Collections\EntryFields;

/**
 * Finds the media used by a content snapshot and records it against the
 * version, so media in use by any retained version cannot be deleted.
 */
class ContentMediaReferences
{
    public function __construct(
        private readonly BlockRegistry $blocks,
        private readonly EntryFields $entryFields,
    ) {}

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array<string, int> Media IDs keyed by path in the snapshot.
     */
    public function extract(array $snapshot): array
    {
        $references = [];

        foreach (['featured_image_id', 'seo.og_image_id'] as $field) {
            $id = data_get($snapshot, $field);

            if (is_int($id)) {
                $references[$field] = $id;
            }
        }

        // A collection entry keeps its content in fields instead of blocks.
        if (is_array($snapshot['values'] ?? null)) {
            $fields = ContentCollection::query()->with('schema')->find($snapshot['collection_id'] ?? null)?->fields() ?? [];
            $references += $this->entryFields->mediaReferences($snapshot['values'], $fields);
        }

        return $references + $this->blocks->mediaReferences($snapshot['blocks'] ?? []);
    }

    public function record(ContentVersion $version): void
    {
        $rows = [];

        foreach ($this->extract($version->content) as $field => $mediaId) {
            $rows[] = [
                'media_id' => $mediaId,
                'content_version_id' => $version->getKey(),
                'field' => $field,
            ];
        }

        if ($rows !== []) {
            MediaReference::insert($rows);
        }
    }
}
