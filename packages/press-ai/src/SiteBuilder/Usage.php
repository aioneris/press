<?php

namespace Aioneris\PressAi\SiteBuilder;

use Aioneris\PressAi\LanguageModels\JsonResult;
use Aioneris\PressAi\Pictures\GeneratedPictures;
use Aioneris\PressAi\Pictures\PictureSource;

/**
 * Tokens used across the requests of one generation, and the pictures it
 * fetched: generated pictures are paid for, stock photos are free.
 */
final class Usage
{
    public int $requests = 0;

    public int $inputTokens = 0;

    public int $cachedInputTokens = 0;

    public int $outputTokens = 0;

    public ?string $provider = null;

    public ?string $model = null;

    /** Where pictures were asked from: Pictures::DRAWN, STOCK or GENERATED. */
    public ?string $pictures = null;

    public int $picturesGenerated = 0;

    public ?string $pictureModel = null;

    public int $stockPhotos = 0;

    public function add(JsonResult $result): void
    {
        $this->requests++;
        $this->inputTokens += $result->inputTokens;
        $this->cachedInputTokens += $result->cachedInputTokens;
        $this->outputTokens += $result->outputTokens;
        $this->provider = $result->provider;
        $this->model = $result->model;
    }

    public function addPicture(PictureSource $source): void
    {
        $this->picturesGenerated++;

        if ($source instanceof GeneratedPictures) {
            $this->pictureModel = $source->model();
        }
    }
}
