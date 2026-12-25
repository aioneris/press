<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Services\Newsletter\Suppressions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Where Resend, Postmark or Mailgun report bounces and spam complaints. The
 * secret in the address proves it is the mail service: staff copy the
 * address from the newsletter page into the service's webhook settings.
 */
class MailWebhookController extends Controller
{
    public function __invoke(Request $request, Suppressions $suppressions, string $provider, string $token): JsonResponse
    {
        abort_unless($suppressions->validToken($token), 404);

        return response()->json(['suppressed' => $suppressions->fromWebhook($provider, (array) $request->json()->all())]);
    }
}
