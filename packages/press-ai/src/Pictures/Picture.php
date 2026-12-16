<?php

namespace Chikaima\PressAi\Pictures;

/**
 * A picture fetched for a site, waiting in the temporary directory until
 * the template installer moves it into the media library.
 */
final class Picture
{
    public function __construct(
        public readonly string $path,
        public readonly string $extension,
        /** Who to thank, saved as the media caption (stock photos). */
        public readonly ?string $credit = null,
    ) {}

    /**
     * Save downloaded bytes to a temporary file.
     */
    public static function store(string $bytes, string $extension, ?string $credit = null): self
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'press-ai-picture-');
        file_put_contents($path, $bytes);

        return new self($path, $extension, $credit);
    }

    public function discard(): void
    {
        if (is_file($this->path)) {
            @unlink($this->path);
        }
    }
}
