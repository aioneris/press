<?php

namespace Aioneris\PressAi\Pictures;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Pictures made for the site by OpenAI's image model. Each one costs money,
 * so the build counts them and the owner can see how many were made.
 */
final class GeneratedPictures implements PictureSource
{
    public const API = 'https://api.openai.com/v1/images/generations';

    public function __construct(
        private readonly string $apiKey,
        private readonly string $model,
        private readonly string $quality,
    ) {}

    public function find(string $subject, string $style): ?Picture
    {
        $prompt = Str::limit(trim(
            "A photograph for a business website: {$subject}. "
            .'The business: '.$style.' '
            .'Natural light, realistic, warm and inviting. No text, letters, logos or watermarks.'
        ), 2000, '');

        try {
            $response = Http::withToken($this->apiKey)
                ->timeout(180)
                ->post(self::API, [
                    'model' => $this->model,
                    'prompt' => $prompt,
                    'size' => '1536x1024',
                    'quality' => $this->quality,
                    'output_format' => 'jpeg',
                    'n' => 1,
                ]);

            $bytes = base64_decode((string) $response->json('data.0.b64_json'), true);

            if (! $response->successful() || $bytes === false || $bytes === '') {
                Log::warning('An image could not be generated.', ['status' => $response->status(), 'error' => $response->json('error.message')]);

                return null;
            }

            return Picture::store($bytes, 'jpg');
        } catch (Throwable $e) {
            Log::warning('An image could not be generated.', ['error' => $e->getMessage()]);

            return null;
        }
    }

    public function paid(): bool
    {
        return true;
    }

    public function model(): string
    {
        return $this->model;
    }
}
