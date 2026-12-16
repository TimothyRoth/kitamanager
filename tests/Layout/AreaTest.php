<?php

namespace App\Tests\Layout;

use App\Enum\BoxDistance;
use App\Layout\Area;
use App\Layout\SideDistances;
use PHPUnit\Framework\TestCase;

final class AreaTest extends TestCase
{
    public function testTheTvShowsAnAreaWithADistanceToEverySide(): void
    {
        $leftHalf = new Area(0, 0, 24, 24);

        self::assertSame(1.0, $leftHalf->left());
        self::assertSame(48.0, $leftHalf->shownWidth());
        self::assertEqualsWithDelta(1.7778, $leftHalf->top(), 0.0001);
        self::assertEqualsWithDelta(96.4444, $leftHalf->shownHeight(), 0.0001);
    }

    public function testTheDistanceIsTheSameLengthInBothDirections(): void
    {
        $lowerRightQuarter = new Area(24, 12, 24, 12);

        self::assertSame(51.0, $lowerRightQuarter->left());
        self::assertEqualsWithDelta(51.7778, $lowerRightQuarter->top(), 0.0001);
        self::assertEqualsWithDelta(46.4444, $lowerRightQuarter->shownHeight(), 0.0001);
        // 48 % of 16 against 46.4444 % of 9
        self::assertEqualsWithDelta(1.8373, $lowerRightQuarter->shownRatio(), 0.0001);
    }

    public function testAnAreaWithoutDistanceTakesItsWholeCells(): void
    {
        $lowerRightQuarter = new Area(24, 12, 24, 12, SideDistances::all(BoxDistance::NONE));

        self::assertSame([50.0, 50.0, 50.0, 50.0], [$lowerRightQuarter->left(), $lowerRightQuarter->top(), $lowerRightQuarter->shownWidth(), $lowerRightQuarter->shownHeight()]);
        self::assertSame([960.0, 540.0], [$lowerRightQuarter->shownWidthOnTheScreen(), $lowerRightQuarter->shownHeightOnTheScreen()]);
    }

    public function testAWideDistanceIsTwiceTheNarrowOne(): void
    {
        $leftHalf = new Area(0, 0, 24, 24, SideDistances::all(BoxDistance::WIDE));

        self::assertSame(2.0, $leftHalf->left());
        self::assertSame(46.0, $leftHalf->shownWidth());
        self::assertEqualsWithDelta(3.5556, $leftHalf->top(), 0.0001);
    }

    public function testEachSideKeepsItsOwnDistance(): void
    {
        $leftHalf = new Area(0, 0, 24, 24, new SideDistances(BoxDistance::WIDE, BoxDistance::NONE, BoxDistance::NARROW, BoxDistance::NARROW));

        self::assertSame(1.0, $leftHalf->left());
        self::assertSame(49.0, $leftHalf->shownWidth());
        self::assertEqualsWithDelta(3.5556, $leftHalf->top(), 0.0001);
        // 100 % less two and one distance of 16/9 %
        self::assertEqualsWithDelta(94.6667, $leftHalf->shownHeight(), 0.0001);
    }

    public function testAreasOverlapOnlyWhereTheyShareACell(): void
    {
        $area = new Area(10, 10, 10, 5);

        self::assertTrue($area->overlaps(new Area(19, 14, 10, 5)));
        self::assertTrue($area->overlaps(new Area(12, 11, 2, 2)));
        self::assertFalse($area->overlaps(new Area(20, 10, 10, 5)));
        self::assertFalse($area->overlaps(new Area(10, 15, 10, 5)));
    }
}
