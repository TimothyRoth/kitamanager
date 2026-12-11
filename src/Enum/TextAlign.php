<?php

namespace App\Enum;

/**
 * Where the lines of a title or a text stand in their box. The values are
 * those of the "align" attribute, which is what the slide carries.
 */
enum TextAlign: string
{
    case LEFT = 'left';
    case CENTER = 'center';
    case RIGHT = 'right';
}
