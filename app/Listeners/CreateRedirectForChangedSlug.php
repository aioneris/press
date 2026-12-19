<?php

namespace App\Listeners;

use App\Events\Content\ContentPublished;
use App\Services\Website\Redirects;

/**
 * A published page or post that moves to a new slug keeps its old address
 * working through a 301 redirect.
 */
class CreateRedirectForChangedSlug
{
    public function __construct(private readonly Redirects $redirects) {}

    public function handle(ContentPublished $event): void
    {
        $this->redirects->forSlugChange($event->contentType, $event->previousSlug, $event->slug, $event->contentId);
    }
}
