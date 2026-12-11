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
     * A cropped image is moved by its focus, an image shown whole is centred.
     */
    private function offset(float $length, int $focus): float
    {
        return round((100 - $length) * ($this->fillsItsBox ? $focus : 50) / 100, 4);
    }

    /**
     * @return array{x: int, y: int, w: int, h: int, id: int, fill: bool, focusX: int, focusY: int}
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
