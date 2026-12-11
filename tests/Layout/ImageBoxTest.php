<?php

namespace App\Tests\Layout;

use App\Layout\Area;
use App\Layout\ImageBox;
use App\Layout\ImageFrame;
use PHPUnit\Framework\TestCase;

/**
 * The box is the left half of the screen: on the TV it is 0.8848 times as
 * wide as it is high. A square image is wider than that, one of 1 : 4 narrower.
 */
final class ImageBoxTest extends TestCase
{
    public function testAnImageShownWholeIsCentredInTheDirectionItDoesNotFill(): void
    {
        self::assertFrame(0, 5.7604, 100, 88.4793, $this->box(false)->frameOf(1000, 1000));
        self::assertFrame(35.8724, 0, 28.2552, 100, $this->box(false)->frameOf(500, 2000));
    }

    public function testAnImageThatFillsItsBoxReachesBeyondItWhereItIsCutOff(): void
    {
        self::assertFrame(-6.5104, 0, 113.0208, 100, $this->box(true)->frameOf(1000, 1000));
        self::assertFrame(0, -126.9585, 100, 353.9171, $this->box(true)->frameOf(500, 2000));
    }

    public function testTheFocusChoosesThePartThatStaysVisible(): void
    {
        self::assertFrame(0, 0, 113.0208, 100, $this->box(true, 0, 0)->frameOf(1000, 1000));
        self::assertFrame(-13.0208, 0, 113.0208, 100, $this->box(true, 100, 0)->frameOf(1000, 1000));
        self::assertFrame(0, -253.9171, 100, 353.9171, $this->box(true, 0, 100)->frameOf(500, 2000));
    }

    public function testTheFocusDoesNotMoveAnImageShownWhole(): void
    {
        self::assertFrame(0, 5.7604, 100, 88.4793, $this->box(false, 0, 100)->frameOf(1000, 1000));
    }

    private function box(bool $fillsItsBox, int $focusX = 50, int $focusY = 50): ImageBox
    {
        return new ImageBox(new Area(0, 0, 24, 24), 1, $fillsItsBox, $focusX, $focusY);
    }

    private static function assertFrame(float $left, float $top, float $width, float $height, ImageFrame $frame): void
    {
        self::assertEqualsWithDelta([$left, $top, $width, $height], [$frame->left, $frame->top, $frame->width, $frame->height], 0.001);
    }
}
