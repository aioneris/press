<?php

namespace App\Services\Apps;

use App\Enums\EntryFieldType;
use App\Models\AppFile;
use App\Models\AppRecord;
use App\Services\Media\MediaUploader;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Files on records: checked like media uploads, stored on the private disk
 * and deleted with their record.
 */
class RecordFiles
{
    public function __construct(private readonly MediaUploader $uploads) {}

    /**
     * Check an upload for a field without storing it.
     *
     * @param  array<string, mixed>  $field
     * @return array{contents: string, mime: string, extension: string, filename: string, width: int|null, height: int|null}
     *
     * @throws ValidationException
     */
    public function check(array $field, UploadedFile $file): array
    {
        try {
            $checked = $this->uploads->check($file);
        } catch (ValidationException $e) {
            throw ValidationException::withMessages(["values.{$field['key']}" => $e->validator->errors()->first()]);
        }

        if ($field['type'] === EntryFieldType::Image->value && ! str_starts_with($checked['mime'], 'image/')) {
            throw ValidationException::withMessages(["values.{$field['key']}" => __('Choose a picture.')]);
        }

        return $checked;
    }

    /**
     * Store a checked upload. Runs inside the caller's transaction; if that
     * fails, the file is taken away again by forget().
     *
     * @param  array{contents: string, mime: string, extension: string, filename: string, width: int|null, height: int|null}  $checked
     */
    public function store(AppRecord $record, string $fieldKey, array $checked): AppFile
    {
        $disk = (string) config('cms.media.private_disk');
        $path = sprintf('app-files/%s/%s.%s', now()->format('Y/m'), Str::lower((string) Str::ulid()), $checked['extension']);
        $options = config("filesystems.disks.{$disk}.driver") === 's3' ? [] : ['visibility' => 'private'];

        if (Storage::disk($disk)->put($path, $checked['contents'], $options) === false) {
            throw ValidationException::withMessages(["values.{$fieldKey}" => __('The file could not be stored. Try again later.')]);
        }

        $file = new AppFile;
        $file->forceFill([
            'record_id' => $record->getKey(), 'field_key' => $fieldKey, 'disk' => $disk, 'path' => $path,
            'filename' => $checked['filename'], 'mime_type' => $checked['mime'], 'size' => strlen($checked['contents']),
        ])->save();

        return $file;
    }

    /**
     * Delete files and, once that is final, what is stored.
     *
     * @param  iterable<AppFile>  $files
     */
    public function delete(iterable $files): void
    {
        foreach ($files as $file) {
            $file->delete();
            DB::afterCommit(fn () => Storage::disk($file->disk)->delete($file->path));
        }
    }

    /**
     * @param  list<AppFile>  $files  Stored in a transaction that was rolled back.
     */
    public function forget(array $files): void
    {
        foreach ($files as $file) {
            Storage::disk($file->disk)->delete($file->path);
        }
    }
}
