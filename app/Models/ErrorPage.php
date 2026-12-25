<?php

namespace App\Models;

use App\Services\Website\PublicMedia;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Throwable;

/**
 * The text shown on one of the website's error pages. There is exactly one
 * per status in STATUSES: they are made with default text when the site is
 * set up (or when the Error pages list is first opened) and can be edited
 * but not deleted. Without a row, the default text is shown.
 *
 * @property int $status
 * @property string $heading
 * @property string $message
 * @property string|null $button_label
 * @property string|null $button_url
 * @property int|null $image_id A picture from the media library.
 * @property string $style One of STYLES: how the words and the picture are laid out.
 */
class ErrorPage extends Model
{
    /** In the order the admin list shows them. */
    public const STATUSES = [404, 403, 429, 500, 503];

    /** How a page is laid out. Without a picture each one is the words, centred. */
    public const STYLES = [
        'centered' => 'Centred, the picture above the words',
        'split' => 'Side by side, the picture beside the words',
        'cover' => 'Full picture, the words over it',
    ];

    public const DEFAULT_STYLE = 'centered';

    protected $fillable = ['status', 'heading', 'message', 'button_label', 'button_url', 'image_id', 'style', 'updated_by'];

    protected $attributes = ['style' => self::DEFAULT_STYLE];

    protected function casts(): array
    {
        return ['status' => 'integer', 'image_id' => 'integer'];
    }

    /**
     * @return BelongsTo<Media, $this>
     */
    public function image(): BelongsTo
    {
        return $this->belongsTo(Media::class, 'image_id');
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function editor(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    /**
     * What the page is for, as the admin list names it.
     */
    public static function purpose(int $status): string
    {
        return match ($status) {
            403 => __('Access denied'),
            404 => __('Page not found'),
            429 => __('Too many requests'),
            503 => __('Down for maintenance'),
            default => __('Something went wrong'),
        };
    }

    /**
     * @return array{heading: string, message: string, button_label: string|null, button_url: string|null}
     */
    public static function defaults(int $status): array
    {
        $home = ['button_label' => __('Back to the homepage'), 'button_url' => '/'];

        return match ($status) {
            403 => ['heading' => __('Access denied'), 'message' => __('You do not have permission to view this page.'), ...$home],
            404 => ['heading' => __('Page not found'), 'message' => __('The page you are looking for does not exist or has moved.'), ...$home],
            429 => ['heading' => __('Too many requests'), 'message' => __('Please wait a moment and try again.'), ...$home],
            503 => ['heading' => __('Down for maintenance'), 'message' => __('We are making some improvements and will be back soon.'), 'button_label' => null, 'button_url' => null],
            default => ['heading' => __('Something went wrong'), 'message' => __('An unexpected error occurred on our side. Please try again shortly.'), ...$home],
        };
    }

    /**
     * Make any missing error page with its default text. Edited ones are left alone.
     */
    public static function ensureAll(): void
    {
        $existing = static::query()->pluck('status')->all();

        foreach (array_diff(self::STATUSES, $existing) as $status) {
            static::query()->create(['status' => $status, ...self::defaults($status)]);
        }
    }

    /**
     * What to show for a status: the saved text, picture and style, or the
     * default text if there is none or the database cannot be read (the error
     * may be the database). Only a public picture is ever shown.
     *
     * @return array{heading: string, message: string, button_label: string|null, button_url: string|null, image?: array<string, mixed>|null, style?: string}
     */
    public static function contentFor(int $status): array
    {
        $status = in_array($status, self::STATUSES, true) ? $status : 500;

        try {
            $page = static::query()->where('status', $status)->first();
        } catch (Throwable) {
            $page = null;
        }

        if ($page === null) {
            return self::defaults($status);
        }

        try {
            $image = $page->image_id === null ? null : (new PublicMedia)->image($page->image_id);
        } catch (Throwable) {
            $image = null;
        }

        return [
            'heading' => $page->heading,
            'message' => $page->message,
            'button_label' => filled($page->button_label) && filled($page->button_url) ? $page->button_label : null,
            'button_url' => filled($page->button_label) && filled($page->button_url) ? $page->button_url : null,
            'image' => $image,
            'style' => $image === null ? self::DEFAULT_STYLE : self::style($page->style),
        ];
    }

    /**
     * A known style, or the default one.
     */
    public static function style(?string $style): string
    {
        return array_key_exists((string) $style, self::STYLES) ? (string) $style : self::DEFAULT_STYLE;
    }

    /**
     * Put the default text back. The picture and style are kept.
     */
    public function restoreDefaults(?User $editor = null): void
    {
        $this->fill([...self::defaults($this->status), 'updated_by' => $editor?->getKey()])->save();
    }

    public function isDefault(): bool
    {
        $defaults = self::defaults($this->status);

        return $this->heading === $defaults['heading']
            && $this->message === $defaults['message']
            && $this->button_label === $defaults['button_label']
            && $this->button_url === $defaults['button_url'];
    }
}
