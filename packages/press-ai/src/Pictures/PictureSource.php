<?php

namespace Aioneris\PressAi\Pictures;

/**
 * Where a site's pictures come from: stock photos or an image model.
 */
interface PictureSource
{
    /**
     * A landscape picture of the subject, or null when none could be had.
     * Never throws: a missing picture is drawn instead.
     *
     * @param  string  $subject  What the picture shows, in English.
     * @param  string  $style  The business and its tone, for generated pictures.
     */
    public function find(string $subject, string $style): ?Picture;

    /** Whether each picture costs money (on the key owner's account). */
    public function paid(): bool;
}
