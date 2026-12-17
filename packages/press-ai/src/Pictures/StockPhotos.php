<?php

namespace Aioneris\PressAi\Pictures;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Free stock photos from Pexels (https://www.pexels.com/api/). Pexels
 * allows downloading and hosting its photos; each one's caption credits
 * the photographer and Pexels, as its guidelines ask.
 *
 * (Unsplash is not used: its API terms require hotlinking its servers
 * rather than keeping a copy in the site's own media library.)
 */
final class StockPhotos implements PictureSource
{
    public const API = 'https://api.pexels.com/v1/search';

    /** @var list<int> Photos already used in this site, so no picture repeats. */
    private array $used = [];

    public function __construct(private readonly string $apiKey) {}

    public function find(string $subject, string $style): ?Picture
    {
        try {
            $response = Http::withHeaders(['Authorization' => $this->apiKey])
                ->timeout(20)
                ->get(self::API, ['query' => Str::limit($subject, 100, ''), 'orientation' => 'landscape', 'size' => 'large', 'per_page' => 10]);

            if (! $response->successful()) {
                Log::warning('Pexels search failed.', ['status' => $response->status()]);

                return null;
            }

            $photo = collect((array) $response->json('photos'))
                ->first(fn ($photo) => is_array($photo) && ! in_array($photo['id'] ?? null, $this->used, true) && filled($photo['src']['original'] ?? null));

            if ($photo === null) {
                return null;
            }

            // Pexels resizes on request: a 3:2 crop at a size websites need.
            $download = Http::timeout(30)->get($photo['src']['original'], ['auto' => 'compress', 'cs' => 'tinysrgb', 'fit' => 'crop', 'w' => 1600, 'h' => 1067]);

            if (! $download->successful() || ! str_starts_with((string) $download->header('Content-Type'), 'image/jpeg')) {
                return null;
            }

            $this->used[] = $photo['id'];
            $credit = filled($photo['photographer'] ?? null) ? 'Photo by '.$photo['photographer'].' on Pexels' : 'Photo from Pexels';

            return Picture::store($download->body(), 'jpg', Str::limit($credit, 250, ''));
        } catch (Throwable $e) {
            Log::warning('A stock photo could not be fetched.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    public function paid(): bool
    {
        return false;
    }
}
