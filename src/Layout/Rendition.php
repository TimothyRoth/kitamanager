<?php

namespace App\Layout;

/**
 * The part of an image that its box shows, at the size the TV shows it. A
 * TV is given this instead of the whole image, so that all images of a slide
 * together take no more memory than one screen.
 */
final readonly class Rendition
{
    /**
     * @param int $left where the part begins in the image, in pixels of the image
     * @param int $width of the part, in pixels of the image
     * @param int $shownWidth pixels of the rendition, never more than the part has
     * @param ImageFrame $frame where the rendition stands in its box
     */
    public function __construct(
        public int $left,
        public int $top,
        public int $width,
        public int $height,
        public int $shownWidth,
        public int $shownHeight,
        public ImageFrame $frame,
    ) {
    }

    /**
     * Equal for two renditions that are the same picture.
     */
    public function key(): string
    {
        return sprintf('%d,%d,%dx%d>%dx%d', $this->left, $this->top, $this->width, $this->height, $this->shownWidth, $this->shownHeight);
    }
}
