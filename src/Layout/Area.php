<?php

namespace App\Layout;

use App\Enum\BoxDistance;

/**
 * A rectangle on the slide, counted in cells of a raster of COLUMNS × ROWS
 * over the whole screen. On the TV it keeps its distance to its neighbours
 * and to the edge of the screen.
 */
final readonly class Area
{
    public const COLUMNS = 48;
    public const ROWS = 24;

    /**
     * A distance has the same length in both directions: vertically it takes
     * 16/9 as many percent of the height as it takes of the width.
     */
    private const SCREEN_RATIO = 16 / 9;

    /**
     * The slider page on the TVs is 1920 × 1080 pixels: docs/smart-tv-html-gadget.html
     * fixes viewport and frame. Whether a TV puts more than one pixel of its
     * screen behind each of them has not been checked.
     */
    private const SCREEN_WIDTH_IN_PIXELS = 1920;
    private const SCREEN_HEIGHT_IN_PIXELS = 1080;

    public function __construct(
        public int $x,
        public int $y,
        public int $width,
        public int $height,
        public SideDistances $distance = new SideDistances(BoxDistance::NARROW, BoxDistance::NARROW, BoxDistance::NARROW, BoxDistance::NARROW),
    ) {
    }

    public function isOnTheScreen(): bool
    {
        return $this->x >= 0 && $this->y >= 0
            && $this->x + $this->width <= self::COLUMNS
            && $this->y + $this->height <= self::ROWS;
    }

    public function isAtLeast(int $width, int $height): bool
    {
        return $this->width >= $width && $this->height >= $height;
    }

    public function overlaps(self $other): bool
    {
        return $this->x < $other->x + $other->width && $other->x < $this->x + $this->width
            && $this->y < $other->y + $other->height && $other->y < $this->y + $this->height;
    }

    /**
     * @return float percent of the screen width
     */
    public function left(): float
    {
        return round($this->x / self::COLUMNS * 100 + $this->distance->left->percentOfTheScreenWidth(), 4);
    }

    /**
     * @return float percent of the screen height
     */
    public function top(): float
    {
        return round($this->y / self::ROWS * 100 + $this->distance->top->percentOfTheScreenWidth() * self::SCREEN_RATIO, 4);
    }

    /**
     * @return float percent of the screen width
     */
    public function shownWidth(): float
    {
        $distances = $this->distance->left->percentOfTheScreenWidth() + $this->distance->right->percentOfTheScreenWidth();

        return round($this->width / self::COLUMNS * 100 - $distances, 4);
    }

    /**
     * @return float percent of the screen height
     */
    public function shownHeight(): float
    {
        $distances = $this->distance->top->percentOfTheScreenWidth() + $this->distance->bottom->percentOfTheScreenWidth();

        return round($this->height / self::ROWS * 100 - $distances * self::SCREEN_RATIO, 4);
    }

    /**
     * @return float pixels of the slider page
     */
    public function shownWidthOnTheScreen(): float
    {
        return $this->shownWidth() / 100 * self::SCREEN_WIDTH_IN_PIXELS;
    }

    /**
     * @return float pixels of the slider page
     */
    public function shownHeightOnTheScreen(): float
    {
        return $this->shownHeight() / 100 * self::SCREEN_HEIGHT_IN_PIXELS;
    }

    /**
     * Width divided by height of what the TV shows, in equal units.
     */
    public function shownRatio(): float
    {
        return $this->shownWidth() * self::SCREEN_RATIO / $this->shownHeight();
    }

    /**
     * @return array{x: int, y: int, w: int, h: int, distance: array{top: string, right: string, bottom: string, left: string}}
     */
    public function toArray(): array
    {
        return ['x' => $this->x, 'y' => $this->y, 'w' => $this->width, 'h' => $this->height, 'distance' => $this->distance->toArray()];
    }
}
