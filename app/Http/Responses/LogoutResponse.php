<?php

namespace App\Http\Responses;

use App\Support\Features;
use Inertia\Inertia;
use Laravel\Fortify\Http\Responses\LogoutResponse as FortifyLogoutResponse;

/**
 * Signing out also makes what the browser remembers of personal pages
 * unreadable, so going back on a shared computer shows nothing of them.
 */
class LogoutResponse extends FortifyLogoutResponse
{
    public function toResponse($request)
    {
        if (Features::apps() && ! $request->wantsJson()) {
            Inertia::clearHistory();
        }

        return parent::toResponse($request);
    }
}
