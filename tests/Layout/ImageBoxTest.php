<?php

namespace App\Tests\Layout;

use App\Layout\Area;
use App\Layout\ImageBox;
use App\Layout\ImageFrame;
use App\Layout\Rendition;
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

    /**
     * On the TV the box is 921.6 × 1041.6 pixels.
     */
    public function testTheRenditionOfAFillingImageIsThePartTheBoxShowsAtItsOwnSizeWhenThatIsSmaller(): void
    {
        $rendition = $this->box(true)->renditionOf(1000, 1000);

        self::assertSame([58, 0, 885, 1000, 885, 1000], self::numbersOf($rendition));
        self::assertFrame(0, 0, 100, 100, $rendition->frame);
    }

    public function testTheRenditionOfALargeImageIsScaledDownToThePixelsOfTheBox(): void
    {
        self::assertSame([230, 0, 3539, 4000, 922, 1042], self::numbersOf($this->box(true)->renditionOf(4000, 4000)));
    }

    public function testTheRenditionOfAnImageShownWholeIsAllOfItWhereItStands(): void
    {
        $rendition = $this->box(false)->renditionOf(500, 2000);

        self::assertSame([0, 0, 500, 2000, 260, 1042], self::numbersOf($rendition));
        self::assertFrame(35.8724, 0, 28.2552, 100, $rendition->frame);
    }

    public function testTheFocusChoosesThePartOfTheRendition(): void
    {
        self::assertSame([0, 0, 885, 1000, 885, 1000], self::numbersOf($this->box(true, 0, 0)->renditionOf(1000, 1000)));
        self::assertSame([115, 0, 885, 1000, 885, 1000], self::numbersOf($this->box(true, 100, 0)->renditionOf(1000, 1000)));
    }

    public function testARenditionStaysTheSameWhereTheBoxOnlyMovesOrTheFocusOfAWholeImageChanges(): void
    {
        $rendition = $this->box(false)->renditionOf(1000, 1000);

        self::assertSame($rendition->key(), (new ImageBox(new Area(24, 0, 24, 24), 1, false, 50, 50))->renditionOf(1000, 1000)->key());
        self::assertSame($rendition->key(), $this->box(false, 0, 100)->renditionOf(1000, 1000)->key());
        self::assertNotSame($this->box(true, 0, 0)->renditionOf(1000, 1000)->key(), $this->box(true, 100, 0)->renditionOf(1000, 1000)->key());
        self::assertNotSame($rendition->key(), (new ImageBox(new Area(0, 0, 24, 12), 1, false, 50, 50))->renditionOf(1000, 1000)->key());
    }

    private function box(bool $fillsItsBox, int $focusX = 50, int $focusY = 50): ImageBox
    {
        return new ImageBox(new Area(0, 0, 24, 24), 1, $fillsItsBox, $focusX, $focusY);
    }

    /**
     * @return list<int>
     */
    private static function numbersOf(Rendition $rendition): array
    {
        return [$rendition->left, $rendition->top, $rendition->width, $rendition->height, $rendition->shownWidth, $rendition->shownHeight];
    }

    private static function assertFrame(float $left, float $top, float $width, float $height, ImageFrame $frame): void
    {
        self::assertEqualsWithDelta([$left, $top, $width, $height], [$frame->left, $frame->top, $frame->width, $frame->height], 0.001);
    }
}
