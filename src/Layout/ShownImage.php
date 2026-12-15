<?php

namespace App\Layout;

/**
 * The file a box shows of an image, and where it stands in the box.
 */
final readonly class ShownImage
{
    public function __construct(
        public string $url,
        public ImageFrame $frame,
    ) {
    }
}
