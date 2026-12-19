<?php

namespace App\Services\Collections;

use App\Models\ContentCollection;
use App\Models\ContentVersion;
use App\Models\Entry;

/**
 * The entry a page is being made for, as layout blocks see it: public
 * fields only, from one version.
 */
final readonly class EntryContext
{
    /**
     * @param  array<string, array<string, mixed>>  $fields  Public field definitions by key.
     * @param  array<string, mixed>  $values
     */
    private function __construct(
        public Entry $entry,
        public ContentVersion $version,
        public ContentCollection $collection,
        public array $fields,
        public array $values,
    ) {}

    public static function make(Entry $entry, ContentVersion $version): self
    {
        $fields = $entry->collection->publicFields();

        return new self($entry, $version, $entry->collection, $fields, app(EntryFields::class)->resolve(array_values($fields), (array) $version->get('values', [])));
    }

    /**
     * A field as plain text for a {{placeholder}}. Null for a field that is
     * empty, private or unknown: layouts cannot tell which.
     */
    public function text(string $key): ?string
    {
        $text = match ($key) {
            'title' => $this->version->get('title'),
            'slug' => $this->version->get('slug'),
            'summary' => $this->version->get('excerpt'),
            'url' => ($path = $this->collection->entryPath((string) $this->version->get('slug'))) === null ? null : url($path),
            default => isset($this->fields[$key]) ? app(EntryFields::class)->text($this->fields[$key], $this->values[$key] ?? null) : null,
        };

        return is_string($text) && $text !== '' ? $text : null;
    }
}
