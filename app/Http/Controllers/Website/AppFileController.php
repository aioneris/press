<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\AppFile;
use App\Models\AppRecord;
use App\Services\Apps\AccessRules;
use App\Services\Apps\Records;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A file on a record, such as a CV. The address says nothing: each request
 * is checked against the record's access rules and the field's own.
 */
class AppFileController extends Controller
{
    /** Pictures browsers show safely. Everything else is downloaded. */
    private const INLINE = ['image/jpeg', 'image/png', 'image/webp', 'image/gif', 'image/avif'];

    public function __invoke(Request $request, AccessRules $access, Records $records, int $file): StreamedResponse
    {
        $found = AppFile::query()->with('record.collection.schema')->find($file);
        $record = $found?->record;
        $user = $request->user();

        // Staff who may see every record open private fields too, as in the admin panel.
        $allowed = $record instanceof AppRecord && ($access->staff($user, 'view')
            || ($access->allows($user, $record, 'view') && isset($records->readable($user, $record->collection, $record)[$found->field_key])));

        abort_unless($allowed && Storage::disk($found->disk)->exists($found->path), 404);

        return Storage::disk($found->disk)->response($found->path, $found->filename, [
            'Content-Type' => $found->mime_type,
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ], in_array($found->mime_type, self::INLINE, true) ? 'inline' : 'attachment');
    }
}
