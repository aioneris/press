<?php

namespace App\Enums;

enum PageTemplate: string
{
    case Default = 'default';
    case Landing = 'landing';
    case FullWidth = 'full_width';
    case Narrow = 'narrow';
    case Sidebar = 'sidebar';
    case Blank = 'blank';
    case Docs = 'docs';

    /**
     * @return list<string>
     */
    public static function values(): array
    {
        return array_column(self::cases(), 'value');
    }
}
