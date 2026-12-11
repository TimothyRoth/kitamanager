<?php

namespace App\Layout;

/**
 * Position and size of an image inside its box, in percent of the box.
 */
final readonly class ImageFrame
{
    public function __construct(
        public float $left,
        public float $top,
        public float $width,
        public float $height,
    ) {
    }
}
