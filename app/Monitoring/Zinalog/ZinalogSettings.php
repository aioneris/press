<?php

namespace App\Monitoring\Zinalog;

use App\Models\Setting;
use Throwable;

/**
 * Site Settings › Logging, applied over config/zinalog.php.
 */
final class ZinalogSettings
{
    public const ENABLED = 'logging.zinalog.enabled';

    public const URL = 'logging.zinalog.url';

    public const API_KEY = 'logging.zinalog.api_key';

    public const SERVICE = 'logging.zinalog.service';

    public const LEVEL = 'logging.zinalog.level';

    public const LEVELS = ['error', 'warning', 'info'];

    /**
     * Never throws: a setting that cannot be read leaves Zinalog off.
     */
    public static function apply(): void
    {
        try {
            if (! Setting::getBooleanValue(self::ENABLED, false)) {
                config(['zinalog.enabled' => false]);

                return;
            }

            $level = Setting::getValue(self::LEVEL);

            config([
                'zinalog.url' => self::baseUrl((string) Setting::getValue(self::URL)),
                'zinalog.api_key' => trim((string) Setting::getValue(self::API_KEY)),
                'zinalog.service' => self::service((string) Setting::getValue(self::SERVICE)),
                'zinalog.level' => in_array($level, self::LEVELS, true) ? $level : 'error',
                'zinalog.enabled' => true,
            ]);
        } catch (Throwable) {
            config(['zinalog.enabled' => false]);
        }
    }

    /**
     * The server's address, also when the full ingestion address was pasted.
     */
    public static function baseUrl(string $url): string
    {
        return rtrim((string) preg_replace('#/api/logs/?$#', '', trim($url)), '/');
    }

    /**
     * The name this website's errors are filed under: its domain unless one is set.
     */
    public static function service(string $name): string
    {
        return trim($name) ?: (string) (Setting::getValue('site.url') ?: config('app.name'));
    }
}
