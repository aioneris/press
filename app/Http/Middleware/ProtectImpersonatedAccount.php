<?php

namespace App\Http\Middleware;

use App\Support\ImpersonationSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Staff signed in as a member may look around, but not change how the member
 * signs in or read their two-factor secret. Runs on Fortify's routes.
 */
class ProtectImpersonatedAccount
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_if($request->is('user/*') && ImpersonationSession::isImpersonating(), 403);

        return $next($request);
    }
}
