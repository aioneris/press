<?php

namespace Aioneris\PressAi\Pictures;

/**
 * Where a build's pictures come from, as chosen for the build:
 *
 * - drawn: abstract artwork drawn from two colours (free, always works);
 * - stock: free stock photos (needs PEXELS_API_KEY);
 * - generated: pictures made by an image model (needs an OpenAI key; billed
 *   by OpenAI to that key's account).
 *
 * A source without its key, or a picture that cannot be had, falls back to
 * drawn artwork, so a build never fails for want of a picture.
 */
class Pictures
{
    public const DRAWN = 'drawn';

    public const STOCK = 'stock';

    public const GENERATED = 'generated';

    public const CHOICES = [self::DRAWN, self::STOCK, self::GENERATED];

    public function default(): string
    {
        $choice = (string) config('press-ai.pictures.source', self::DRAWN);

        return in_array($choice, self::CHOICES, true) ? $choice : self::DRAWN;
    }

    /**
     * The source for a choice, or null for drawn artwork (also when the
     * chosen source has no key).
     */
    public function source(string $choice): ?PictureSource
    {
        return match ($choice) {
            self::STOCK => filled($key = config('press-ai.pictures.pexels.api_key'))
                ? new StockPhotos((string) $key)
                : null,
            self::GENERATED => filled($key = config('press-ai.pictures.openai.api_key'))
                ? new GeneratedPictures(
                    (string) $key,
                    (string) config('press-ai.pictures.openai.model', 'gpt-image-1'),
                    (string) config('press-ai.pictures.openai.quality', 'medium'),
                )
                : null,
            default => null,
        };
    }
}
