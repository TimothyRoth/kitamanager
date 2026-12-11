<?php

namespace App\Enum;

/**
 * The sizes a title or a text can have on a slide with a layout. Heights are
 * in percent of the screen height, the unit the TV stylesheets use for text.
 */
enum TextSize: string
{
    case SMALL = 's';
    case NORMAL = 'm';
    case LARGE = 'l';
    case VERY_LARGE = 'xl';

    public function titleHeight(): float
    {
        return match ($this) {
            self::SMALL => 4,
            self::NORMAL => 5,
            self::LARGE => 6.5,
            self::VERY_LARGE => 8,
        };
    }

    public function textHeight(): float
    {
        return match ($this) {
            self::SMALL => 2.5,
            self::NORMAL => 3,
            self::LARGE => 4,
            self::VERY_LARGE => 5,
        };
    }
}
