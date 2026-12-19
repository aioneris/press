<?php

namespace App\Services\Collections;

use App\Models\ContentVersion;
use App\Models\Entry;
use App\Services\Website\BlockPresenter;
use App\Services\Website\PublicMedia;

/**
 * Public data for an entry's page, in the same shape as a page
 * (ContentPresenter::page()), and for the Entry details block.
 */
class EntryPresenter
{
    public function __construct(
        private readonly BlockPresenter $blocks,
        private readonly EntryLayout $layout,
        private readonly EntryFields $fields,
        private readonly PublicMedia $media,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function page(Entry $entry, ContentVersion $version): array
    {
        $path = $entry->collection->entryPath((string) $version->get('slug'));
        $title = (string) $version->get('title');

        return [
            'id' => $entry->getKey(),
            'title' => $title,
            'url' => url('/'.$path),
            'template' => 'default',
            'show_header' => true,
            'show_footer' => true,
            'featured_image' => $this->media->image($version->get('featured_image_id')),
            'blocks' => $this->blocks->present(
                $this->layout->blocks($entry->collection),
                ['entry_id' => $entry->getKey(), 'version_id' => $version->getKey(), 'path' => (string) $path, 'title' => $title],
                EntryContext::make($entry, $version),
            ),
            'toc' => [],
            'css_id' => "entry-{$entry->getKey()}",
            'css_class' => 'collection-'.str_replace('_', '-', $entry->collection->key),
        ];
    }

    public function imageUrl(mixed $mediaId): ?string
    {
        return $this->media->image($mediaId)['url'] ?? null;
    }

    /**
     * @param  array<string, mixed>  $data  The Entry details block's data.
     * @return array<string, mixed>|null
     */
    public function details(array $data, ?EntryContext $entry): ?array
    {
        if ($entry === null) {
            return null;
        }

        $image = ['key' => 'image', 'label' => '', 'type' => 'image', 'text' => null, 'html' => null, 'image' => null, 'url' => null];
        $fields = [];

        foreach ($data['field_keys'] ?: array_keys($entry->fields) as $key) {
            $fields[] = match (true) {
                $key === 'image' => ($picture = $this->media->image($entry->version->get('featured_image_id'))) ? [...$image, 'image' => $picture] : null,
                $key === 'summary' => filled($summary = $entry->version->get('excerpt')) ? [...$image, 'key' => 'summary', 'type' => 'text', 'text' => (string) $summary] : null,
                isset($entry->fields[$key]) => $this->fields->present($entry->fields[$key], $entry->values[$key] ?? null),
                default => null,
            };
        }

        $fields = array_values(array_filter($fields));

        return $fields === [] ? null : ['variant' => $data['variant'], 'heading' => $data['heading'], 'fields' => $fields];
    }
}
