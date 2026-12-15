<?php

namespace App\Enum;

/**
 * How far an element on a slide with a layout keeps from its neighbours and
 * from the edge of the screen, on every side alike.
 */
enum BoxDistance: string
{
    case NONE = 'none';
    case NARROW = 'narrow';
    case WIDE = 'wide';

    public function percentOfTheScreenWidth(): float
    {
        return match ($this) {
            self::NONE => 0.0,
            self::NARROW => 1.0,
            self::WIDE => 2.0,
        };
    }
}
