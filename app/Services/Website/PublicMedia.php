<?php

namespace App\Services\Website;

use App\Enums\MediaVisibility;
use App\Models\Media;
use Illuminate\Support\Number;

/**
 * Batch-loads media for public rendering. Only public files are ever
 * returned: private files never get a URL on a public page, even when a
 * block still references one. The one exception is a member's file that
 * waits for approval: previews and the member's own screens show it through
 * a short-lived signed link.
 */
class PublicMedia
{
    /** @var array<int, Media|null> */
    private array $loaded = [];

    /**
     * @param  iterable<int|null>  $ids
     */
    public function load(iterable $ids): void
    {
        $missing = [];

        foreach ($ids as $id) {
            if (is_int($id) && $id > 0 && ! array_key_exists($id, $this->loaded)) {
                $missing[$id] = $id;
            }
        }

        if ($missing === []) {
            return;
        }

        $found = Media::query()
            ->whereIn('id', array_values($missing))
            ->where(fn ($query) => $query->where('visibility', MediaVisibility::Public->value)->orWhere('awaits_approval', true))
            ->get()
            ->keyBy('id');

        foreach ($missing as $id) {
            $this->loaded[$id] = $found->get($id);
        }
    }

    /**
     * Public image contract, or null when the image is missing or private.
     *
     * @param  bool  $waiting  Also one that waits for approval: the viewer may see the draft it is in.
     * @return array{id: int, url: string, srcset: string|null, alt: string, width: int|null, height: int|null}|null
     */
    public function image(mixed $id, ?string $alt = null, bool $waiting = false): ?array
    {
        $media = $this->find($id, $waiting);

        if (! $media || ! $media->isImage()) {
            return null;
        }

        return [
            'id' => $media->id,
            'url' => $media->url(),
            // Smaller copies for smaller screens, when it has them.
            'srcset' => $media->srcset(),
            'alt' => (string) ($alt ?? $media->alt_text ?? ''),
            'width' => $media->width,
            'height' => $media->height,
        ];
    }

    /**
     * Public download contract for any public file, or null when it is
     * missing or private.
     *
     * @param  bool  $waiting  As for image().
     * @return array{id: int, url: string, name: string, extension: string, size: string, is_image: bool}|null
     */
    public function file(mixed $id, ?string $label = null, bool $waiting = false): ?array
    {
        $media = $this->find($id, $waiting);

        if (! $media) {
            return null;
        }

        return [
            'id' => $media->id,
            'url' => $media->url(),
            'name' => (string) ($label ?: $media->caption ?: pathinfo($media->filename, PATHINFO_FILENAME)),
            'extension' => strtoupper($media->extension),
            'size' => Number::fileSize($media->size, maxPrecision: 1),
            'is_image' => $media->isImage(),
        ];
    }

    private function find(mixed $id, bool $waiting): ?Media
    {
        if (! is_int($id)) {
            return null;
        }

        $this->load([$id]);

        $media = $this->loaded[$id] ?? null;

        return $media?->awaits_approval && ! $waiting && request()->attributes->get(BlockPresenter::PREVIEW) !== true ? null : $media;
    }
}
