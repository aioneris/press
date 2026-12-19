<?php

namespace App\Services\Apps;

use App\Enums\EntryFieldType;
use App\Models\AppFile;
use App\Models\AppRecord;
use App\Models\ContentCollection;
use App\Models\Entry;
use App\Models\User;
use App\Services\Collections\EntryFields;

/**
 * Records, and entries as their own author sees them, ready to show on the
 * website. Only fields the person may see are ever looked at.
 */
class ItemPresenter
{
    public function __construct(
        private readonly Records $records,
        private readonly EntryFields $fields,
        private readonly Relationships $relationships,
    ) {}

    /**
     * Look up what the items of a list link to in one go, before fields()
     * is asked for each of them.
     *
     * @param  iterable<AppRecord|Entry>  $items
     * @param  list<string>  $only
     */
    public function prepare(ContentCollection $collection, iterable $items, ?User $viewer, array $only): void
    {
        foreach ($collection->publicFields() as $key => $field) {
            if ($field['type'] !== EntryFieldType::Relationship->value || ! in_array($key, $only, true)) {
                continue;
            }

            $ids = [];

            foreach ($items as $item) {
                $values = $item instanceof Entry ? ($item->draftVersion ?? $item->publishedVersion)?->get('values', []) : $item->values;
                array_push($ids, ...array_values((array) ($values[$key] ?? [])));
            }

            $this->relationships->prepare($field, $ids, $viewer);
        }
    }

    /**
     * What somebody who opens an item sees of it.
     *
     * @param  list<string>  $only  Field keys, in order. Empty: all of them.
     * @return list<array<string, mixed>>
     */
    public function fields(AppRecord|Entry $item, ?User $viewer, array $only = []): array
    {
        if ($item instanceof Entry) {
            $version = $item->draftVersion ?? $item->publishedVersion;
            $fields = $item->collection->publicFields();
            $values = (array) $version?->get('values', []);
        } else {
            $fields = $this->records->readable($viewer, $item->collection, $item, $only);
            $values = (array) $item->values;
        }

        $chosen = $only === [] ? $fields : array_filter(array_replace(array_flip($only), array_intersect_key($fields, array_flip($only))), is_array(...));
        $values = $this->fields->resolve(array_values($chosen), $values);
        $shown = [];

        foreach ($chosen as $key => $field) {
            $shown[] = $this->field($item, $field, $values[$key] ?? null, $viewer);
        }

        return array_values(array_filter($shown));
    }

    /**
     * @return array{label: string, tone: string}|null
     */
    public function status(AppRecord|Entry $item): ?array
    {
        if ($item instanceof Entry) {
            return MemberEntries::status($item);
        }

        $label = array_column($item->collection->app()['statuses'], 'label', 'key')[$item->status ?? ''] ?? null;

        return $label === null ? null : ['label' => $label, 'tone' => 'plain'];
    }

    public function name(AppRecord|Entry $item): string
    {
        return $item instanceof Entry ? (string) ($item->draft_title ?: $item->published_title) : $item->name();
    }

    /**
     * The address of a live entry.
     */
    public function liveUrl(ContentCollection $collection, AppRecord|Entry $item): ?string
    {
        $path = $item instanceof Entry && $item->isLive() ? $collection->entryPath((string) $item->published_slug) : null;

        return $path === null ? null : '/'.$path;
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array<string, mixed>|null
     */
    private function field(AppRecord|Entry $item, array $field, mixed $value, ?User $viewer): ?array
    {
        $type = EntryFieldType::from($field['type']);

        if ($type === EntryFieldType::Relationship) {
            $links = $this->relationships->visible($field, (array) $value, $viewer);

            return $links === [] ? null : EntryFields::links($field, $links);
        }

        if ($item instanceof Entry || ! $type->isMedia()) {
            // Entries come here as their own author sees them, files that wait for approval included.
            return $this->fields->present($field, $value, waiting: $item instanceof Entry);
        }

        /** @var AppFile|null $file */
        $file = $value === null ? null : $item->files->firstWhere('id', $value);

        return $file === null ? null : [
            'key' => $field['key'], 'label' => $field['label'], 'type' => $type->value, 'html' => null,
            'text' => $file->filename,
            'url' => $type === EntryFieldType::Image ? null : $file->url(),
            'image' => $type === EntryFieldType::Image ? ['id' => $file->getKey(), 'url' => $file->url(), 'alt' => $file->filename, 'width' => null, 'height' => null] : null,
        ];
    }
}
