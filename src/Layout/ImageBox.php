<?php

namespace App\Layout;

/**
 * Where one image of an article stands. It is shown whole inside the box, or
 * it fills the box and the focus says which part stays visible.
 */
final readonly class ImageBox
{
    /**
     * @param int $focusX 0 shows the left end of an image wider than its box, 100 the right end
     * @param int $focusY 0 shows the top of an image taller than its box, 100 the bottom
     */
    public function __construct(
        public Area $area,
        public int $imageId,
        public bool $fillsItsBox,
        public int $focusX,
        public int $focusY,
    ) {
    }

    /**
     * The TVs get finished numbers: their engine is too old to be trusted
     * with fitting or cropping an image itself.
     */
    public function frameOf(int $imageWidth, int $imageHeight): ImageFrame
    {
        $widthInBoxWidths = ($imageWidth / $imageHeight) / $this->area->shownRatio();
        $isLimitedByItsWidth = $widthInBoxWidths > 1;

        if ($this->fillsItsBox === $isLimitedByItsWidth) {
            $width = round($widthInBoxWidths * 100, 4);

            return new ImageFrame($this->offset($width, $this->focusX), 0, $width, 100);
        }

        $height = round(100 / $widthInBoxWidths, 4);

        return new ImageFrame(0, $this->offset($height, $this->focusY), 100, $height);
    }

    /**
     * Only what the box shows, scaled to the pixels it takes on the TV, or
     * left at its own size when it has fewer.
     */
    public function renditionOf(int $imageWidth, int $imageHeight): Rendition
    {
        $frame = $this->frameOf($imageWidth, $imageHeight);
        $shown = new ImageFrame(
            max(0, $frame->left),
            max(0, $frame->top),
            min(100, $frame->left + $frame->width) - max(0, $frame->left),
            min(100, $frame->top + $frame->height) - max(0, $frame->top),
        );

        $left = (int) round(($shown->left - $frame->left) / $frame->width * $imageWidth);
        $top = (int) round(($shown->top - $frame->top) / $frame->height * $imageHeight);
        $width = min($imageWidth - $left, max(1, (int) round($shown->width / $frame->width * $imageWidth)));
        $height = min($imageHeight - $top, max(1, (int) round($shown->height / $frame->height * $imageHeight)));

        $scale = min(
            1,
            $shown->width / 100 * $this->area->shownWidthOnTheScreen() / $width,
            $shown->height / 100 * $this->area->shownHeightOnTheScreen() / $height,
        );

        return new Rendition(
            $left,
            $top,
            $width,
            $height,
            max(1, (int) round($width * $scale)),
            max(1, (int) round($height * $scale)),
            new ImageFrame(round($shown->left, 4), round($shown->top, 4), round($shown->width, 4), round($shown->height, 4)),
        );
    }

    /**
     * A cropped image is moved by its focus, an image shown whole is centred.
     */
    private function offset(float $length, int $focus): float
    {
        return round((100 - $length) * ($this->fillsItsBox ? $focus : 50) / 100, 4);
    }

    /**
     * @return array{x: int, y: int, w: int, h: int, distance: array{top: string, right: string, bottom: string, left: string}, id: int, fill: bool, focusX: int, focusY: int}
     */
    public function toArray(): array
    {
        return [
            ...$this->area->toArray(),
            'id' => $this->imageId,
            'fill' => $this->fillsItsBox,
            'focusX' => $this->focusX,
            'focusY' => $this->focusY,
        ];
    }
}
