<?php

namespace App\Services\Website;

use App\Models\Setting;
use App\Services\Updates\UpdateManager;
use App\Support\SafeUrl;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Public website identity from Site Settings, with safe defaults.
 */
class SiteInfo
{
    public function name(): string
    {
        return (string) (Setting::getValue('site.name') ?: config('site-defaults.site.name', 'Press by C'));
    }

    public function description(): string
    {
        return (string) (Setting::getValue('site.description') ?: '');
    }

    public const SOURCE_URL = 'site.source_url';

    /**
     * Where visitors get the source code this website runs on, as the AGPL
     * asks of a changed version. The official code unless Site Settings
     * names another address. Kept out of the design, which a new website
     * type replaces.
     */
    public function sourceUrl(): string
    {
        $saved = Setting::getValue(self::SOURCE_URL);

        return is_string($saved) && SafeUrl::isSafe($saved, allowRelative: false) ? $saved : self::officialSourceUrl();
    }

    public static function officialSourceUrl(): string
    {
        return 'https://github.com/'.UpdateManager::OFFICIAL_REPOSITORY;
    }

    public const LOGO = 'site.logo';

    public const DARK_LOGO = 'site.logo_dark';

    public const DEFAULT_LOGO = '/logos/logo.png';

    /**
     * Address of the logo for pages: an upload from Site Settings, or the
     * bundled default.
     */
    public function logo(): string
    {
        return $this->logoAddress(Setting::getValue(self::LOGO)) ?? self::DEFAULT_LOGO;
    }

    /**
     * Address of the logo for dark mode, or null to use the normal logo.
     */
    public function darkLogo(): ?string
    {
        return $this->logoAddress(Setting::getValue(self::DARK_LOGO));
    }

    /**
     * Absolute URL of the logo, for structured data and social cards.
     */
    public function logoUrl(): string
    {
        $logo = $this->logo();

        return Str::startsWith($logo, ['http://', 'https://']) ? $logo : url($logo);
    }

    /**
     * Uploads are stored as "logos/name.png" on the public disk (served
     * under /storage), while bundled files live in public/. Older values may
     * already carry a "storage/" prefix or be full addresses.
     */
    private function logoAddress(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        if ($value === '' || str_contains($value, '..')) {
            return null;
        }

        if (Str::startsWith($value, ['http://', 'https://', '/'])) {
            return $value;
        }

        if (Str::startsWith($value, 'storage/') || is_file(public_path($value))) {
            return '/'.$value;
        }

        return Storage::disk('public')->exists($value) ? '/storage/'.$value : '/'.$value;
    }

    public function postsPerPage(): int
    {
        return max(1, min(48, (int) (Setting::getValue('blog.posts_per_page') ?: 9)));
    }

    /**
     * @return 'grid'|'list'
     */
    public function blogLayout(): string
    {
        return Setting::getValue('blog.layout') === 'list' ? 'list' : 'grid';
    }

    /**
     * Data every public page receives.
     *
     * @return array{name: string, description: string, logo: string}
     */
    public function toArray(): array
    {
        return [
            'name' => $this->name(),
            'description' => $this->description(),
            'logo' => $this->logoUrl(),
        ];
    }
}
