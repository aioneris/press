<?php

namespace App\Services\Media;

use App\Models\Media;
use App\Models\User;
use App\Services\Audit\AuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Editing and deleting media library items.
 */
class MediaLibrary
{
    public function __construct(private readonly AuditLogger $audit) {}

    public function updateDetails(User $actor, Media $media, ?string $altText, ?string $caption): Media
    {
        Gate::forUser($actor)->authorize('update', $media);

        validator(
            ['alt_text' => $altText, 'caption' => $caption],
            ['alt_text' => ['nullable', 'string', 'max:500'], 'caption' => ['nullable', 'string', 'max:2000']],
        )->validate();

        $media->update(['alt_text' => $altText, 'caption' => $caption]);

        return $media;
    }

    /**
     * Delete an unused media item and its file. Media used by any retained
     * content version cannot be deleted (also enforced by a foreign key).
     *
     * @throws ValidationException
     */
    public function delete(User $actor, Media $media): void
    {
        Gate::forUser($actor)->authorize('delete', $media);

        DB::transaction(function () use ($actor, $media) {
            if ($media->references()->lockForUpdate()->exists()) {
                throw ValidationException::withMessages([
                    'media' => 'This file is used by existing content and cannot be deleted.',
                ]);
            }

            $media->delete();

            $this->audit->record('media.deleted', $actor, null, [
                'media_id' => $media->getKey(),
                'filename' => $media->filename,
            ]);

            DB::afterCommit(fn () => Storage::disk($media->disk)->delete($media->filePaths()));
        });
    }
}
