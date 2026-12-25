<?php

namespace App\Filament\Content;

use App\Enums\MediaVisibility;
use App\Models\Media;
use App\Services\Media\MediaUploader;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\HtmlString;
use Livewire\Features\SupportFileUploads\TemporaryUploadedFile;

/**
 * Chooses an image (or, with file(), any public file) from the media
 * library, or uploads a new one through MediaUploader (which checks the
 * real file type and re-encodes images).
 */
final class MediaPicker
{
    public static function make(string $name, string $label = 'Image', ?string $previewHeight = null): Select
    {
        return self::picker($name, $label, imagesOnly: true, previewHeight: $previewHeight);
    }

    /**
     * Any public file: PDFs and images.
     */
    public static function file(string $name, string $label = 'File'): Select
    {
        return self::picker($name, $label, imagesOnly: false);
    }

    private static function picker(string $name, string $label, bool $imagesOnly, ?string $previewHeight = null): Select
    {
        $upload = FileUpload::make('file')
            ->label($imagesOnly ? 'Upload an image' : 'Upload a file')
            ->required()
            ->storeFiles(false)
            ->maxSize((int) config('cms.media.max_upload_kb'));

        $upload = $imagesOnly ? $upload->image()->imagePreviewHeight($previewHeight) : $upload->acceptedFileTypes(array_keys((array) config('cms.media.allowed_types')));

        return Select::make($name)
            ->label($label)
            ->searchable()
            ->allowHtml()
            ->native(false)
            ->getSearchResultsUsing(fn (string $search): array => self::options(
                self::query($imagesOnly)->where(fn ($q) => $q->where('filename', 'like', "%{$search}%")->orWhere('alt_text', 'like', "%{$search}%"))->limit(30)->get(),
            ))
            ->options(fn (): array => self::options(self::query($imagesOnly)->latest()->limit(30)->get()))
            ->getOptionLabelUsing(fn ($value): ?string => ($media = Media::find($value)) ? self::label($media) : null)
            ->createOptionForm([
                $upload,
                TextInput::make('alt_text')->label('Alternative text')->maxLength(300)
                    ->helperText('Describe the image for people who cannot see it. Leave empty if it is decorative.'),
            ])
            ->createOptionUsing(function (array $data): int {
                $file = $data['file'];
                $file = is_array($file) ? reset($file) : $file;

                /** @var TemporaryUploadedFile $file */
                return app(MediaUploader::class)->upload(Auth::user(), $file, MediaVisibility::Public, $data['alt_text'] ?? null)->id;
            });
    }

    /**
     * @return Builder<Media>
     */
    private static function query(bool $imagesOnly)
    {
        return Media::query()
            ->where('visibility', MediaVisibility::Public->value)
            ->when($imagesOnly, fn (Builder $query) => $query->where('mime_type', 'like', 'image/%'));
    }

    /**
     * @param  iterable<Media>  $media
     * @return array<int, string>
     */
    private static function options(iterable $media): array
    {
        $options = [];

        foreach ($media as $item) {
            $options[$item->id] = self::label($item);
        }

        return $options;
    }

    private static function label(Media $media): string
    {
        $thumb = $media->isImage()
            ? sprintf('<img src="%s" alt="" style="width:2rem;height:2rem;object-fit:cover;border-radius:.25rem">', e($media->url()))
            : sprintf('<span style="display:inline-grid;place-items:center;width:2rem;height:2rem;border-radius:.25rem;background:#fee2e2;color:#b91c1c;font-size:.6rem;font-weight:700">%s</span>', e(strtoupper($media->extension)));

        return (string) new HtmlString(sprintf(
            '<span style="display:flex;align-items:center;gap:.5rem">%s %s</span>',
            $thumb,
            e($media->isImage() ? ($media->alt_text ?: $media->filename) : $media->filename),
        ));
    }
}
