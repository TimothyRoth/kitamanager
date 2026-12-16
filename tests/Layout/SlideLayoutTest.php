<?php

namespace App\Tests\Layout;

use App\Enum\BoxDistance;
use App\Enum\TextAlign;
use App\Enum\TextSize;
use App\Layout\Area;
use App\Layout\ImageBox;
use App\Layout\InvalidLayoutException;
use App\Layout\SideDistances;
use App\Layout\SlideLayout;
use App\Layout\SlideText;
use App\Layout\TextBox;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SlideLayoutTest extends TestCase
{
    private const TITLE = ['x' => 0, 'y' => 0, 'w' => 48, 'h' => 3, 'distance' => ['top' => 'wide', 'right' => 'narrow', 'bottom' => 'none', 'left' => 'wide'], 'size' => 'l', 'align' => 'right', 'color' => '#e60005'];
    private const TEXT = ['x' => 24, 'y' => 3, 'w' => 24, 'h' => 21, 'distance' => ['top' => 'narrow', 'right' => 'narrow', 'bottom' => 'narrow', 'left' => 'narrow'], 'size' => 'm', 'align' => 'left', 'color' => null, 'html' => '<p>Text</p>'];
    private const IMAGE = ['x' => 0, 'y' => 3, 'w' => 24, 'h' => 21, 'distance' => ['top' => 'none', 'right' => 'none', 'bottom' => 'none', 'left' => 'none'], 'id' => 7, 'fill' => true, 'focusX' => 30, 'focusY' => 50];

    public function testATitleStoredWithoutSideAndColourStandsLeftInTheReadableColour(): void
    {
        $title = ['x' => 0, 'y' => 0, 'w' => 48, 'h' => 3, 'size' => 'l'];

        $layout = SlideLayout::fromArray(['version' => 1, 'title' => $title, 'texts' => [], 'images' => []]);

        self::assertSame(TextAlign::LEFT, $layout->title->align);
        self::assertNull($layout->title->color);
    }

    public function testBoxesStoredWithoutADistanceKeepTheNarrowOne(): void
    {
        $title = ['x' => 0, 'y' => 0, 'w' => 48, 'h' => 3, 'size' => 'l'];
        $image = ['x' => 0, 'y' => 3, 'w' => 24, 'h' => 21, 'id' => 7, 'fill' => true, 'focusX' => 30, 'focusY' => 50];

        $layout = SlideLayout::fromArray(['version' => 1, 'title' => $title, 'texts' => [], 'images' => [$image]]);

        self::assertEquals(SideDistances::all(BoxDistance::NARROW), $layout->title->area->distance);
        self::assertEquals(SideDistances::all(BoxDistance::NARROW), $layout->images[0]->area->distance);
    }

    public function testABoxStoredWithOneDistanceKeepsItOnEverySide(): void
    {
        $layout = SlideLayout::fromArray(['version' => 1, 'title' => [...self::TITLE, 'distance' => 'wide'], 'texts' => [], 'images' => []]);

        self::assertEquals(SideDistances::all(BoxDistance::WIDE), $layout->title->area->distance);
        self::assertSame(['top' => 'wide', 'right' => 'wide', 'bottom' => 'wide', 'left' => 'wide'], $layout->toArray()['title']['distance']);
    }

    #[DataProvider('unknownLooks')]
    public function testATitleOnAnUnknownSideOrInSomethingThatIsNoColourIsRefused(string $key, mixed $value): void
    {
        $this->expectException(InvalidLayoutException::class);

        SlideLayout::fromArray(['version' => 1, 'title' => [...self::TITLE, $key => $value], 'texts' => [], 'images' => []]);
    }

    /**
     * @return iterable<string, array{string, mixed}>
     */
    public static function unknownLooks(): iterable
    {
        yield 'justified' => ['align', 'justify'];
        yield 'a colour name' => ['color', 'red'];
        yield 'markup' => ['color', '#fff" onload="x'];
        yield 'a number' => ['color', 16711680];
        yield 'an unknown distance' => ['distance', 'huge'];
        yield 'a distance in pixels' => ['distance', 19];
        yield 'a side without distance' => ['distance', ['top' => 'wide', 'right' => 'wide', 'bottom' => 'wide']];
        yield 'an unknown distance on one side' => ['distance', ['top' => 'wide', 'right' => 'huge', 'bottom' => 'wide', 'left' => 'wide']];
    }

    public function testAStoredLayoutIsReadAsItWasWritten(): void
    {
        $stored = ['version' => 1, 'title' => self::TITLE, 'texts' => [self::TEXT], 'images' => [self::IMAGE]];

        $layout = SlideLayout::fromArray($stored);

        self::assertSame($stored, $layout->toArray());
        self::assertSame(TextSize::LARGE, $layout->title->size);
        self::assertSame([7], $layout->imageIds());
    }

    public function testALayoutOfTheEarlierShapeHasOneTextThatSaysWhatTheArticlesTextSays(): void
    {
        $earlierText = array_diff_key(self::TEXT, ['html' => true]);

        $layout = SlideLayout::fromArray(['version' => 1, 'title' => self::TITLE, 'text' => $earlierText, 'images' => []], '<p>Alter Text</p>');

        self::assertSame([[...$earlierText, 'html' => '<p>Alter Text</p>']], $layout->toArray()['texts']);
    }

    public function testALayoutOfTheEarlierShapeWithoutTextHasNone(): void
    {
        $layout = SlideLayout::fromArray(['version' => 1, 'title' => self::TITLE, 'text' => null, 'images' => []], '<p>Alter Text</p>');

        self::assertSame([], $layout->texts);
    }

    public function testEveryTextIsCleanedByTheGivenFunction(): void
    {
        $layout = SlideLayout::fromArray(['version' => 1, 'texts' => [self::TEXT, [...self::TEXT, 'x' => 0, 'html' => '<p>Zweiter</p>']]]);

        $cleaned = $layout->withTextsCleanedBy(strtoupper(...));

        self::assertSame(['<P>TEXT</P>', '<P>ZWEITER</P>'], array_map(static fn (SlideText $text) => $text->html, $cleaned->texts));
        self::assertSame($layout->texts[1]->box, $cleaned->texts[1]->box);
    }

    public function testASlideNeedsNeitherTitleNorTextNorImages(): void
    {
        $layout = SlideLayout::fromArray(['version' => 1]);

        self::assertNull($layout->title);
        self::assertSame([], $layout->texts);
        self::assertSame([], $layout->images);
    }

    public function testASlideTakesEightImagesBesideTitleAndText(): void
    {
        $images = [];
        foreach (range(0, 7) as $index) {
            $images[] = new ImageBox(new Area(12 * ($index % 4), 3 + 6 * intdiv($index, 4), 12, 6), $index + 1, true, 50, 50);
        }

        $layout = new SlideLayout(new TextBox(new Area(0, 0, 48, 3), TextSize::NORMAL), [self::slideText(0, 15, 48, 9)], $images);

        self::assertCount(8, $layout->images);
    }

    public function testASlideTakesFourTextsTheSmallestOfThemAsLowAsATitle(): void
    {
        $texts = array_map(static fn (int $y) => self::slideText(0, $y, 16, 3), [0, 3, 6, 9]);

        $layout = new SlideLayout(null, $texts, []);

        self::assertCount(4, $layout->texts);
    }

    public function testBoxesMayTouchEachOtherAndTheEdgeOfTheScreen(): void
    {
        $layout = new SlideLayout(
            new TextBox(new Area(0, 0, 48, 3), TextSize::NORMAL),
            [self::slideText(0, 3, 16, 21)],
            [new ImageBox(new Area(16, 3, 32, 21), 1, false, 50, 50)],
        );

        self::assertCount(1, $layout->images);
    }

    /**
     * @param array<mixed> $stored
     */
    #[DataProvider('layoutsThatBreakARule')]
    public function testALayoutThatBreaksARuleIsRejected(array $stored, string $reason): void
    {
        $this->expectException(InvalidLayoutException::class);
        $this->expectExceptionMessage($reason);

        SlideLayout::fromArray($stored);
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function layoutsThatBreakARule(): iterable
    {
        $image = static fn (array $changes) => [...self::IMAGE, ...$changes];
        $small = static fn (int $id, int $x, int $y = 0) => ['x' => $x, 'y' => $y, 'w' => 8, 'h' => 6, 'id' => $id, 'fill' => false, 'focusX' => 50, 'focusY' => 50];

        yield 'no version' => [['title' => self::TITLE], 'version 1'];
        yield 'a version from the future' => [['version' => 2], 'version 1'];
        yield 'nine images' => [
            ['version' => 1, 'images' => [$small(1, 0), $small(2, 8), $small(3, 16), $small(4, 24), $small(5, 32), $small(6, 40), $small(7, 0, 6), $small(8, 8, 6), $small(9, 16, 6)]],
            'at most 8 images',
        ];
        yield 'title beyond the right edge' => [['version' => 1, 'title' => [...self::TITLE, 'x' => 1]], 'title reaches beyond the screen'];
        yield 'text above the screen' => [['version' => 1, 'texts' => [[...self::TEXT, 'y' => -1]]], 'text reaches beyond the screen'];
        yield 'title too narrow' => [['version' => 1, 'title' => [...self::TITLE, 'w' => 15]], 'smallest allowed is 16 × 3'];
        yield 'text too low' => [['version' => 1, 'texts' => [[...self::TEXT, 'h' => 2]]], 'smallest allowed is 16 × 3'];
        yield 'five texts' => [
            ['version' => 1, 'texts' => array_map(static fn (int $y) => [...self::TEXT, 'x' => 0, 'y' => $y, 'w' => 16, 'h' => 3], [0, 3, 6, 9, 12])],
            'at most 4 texts',
        ];
        yield 'a text without what is written in it' => [['version' => 1, 'texts' => [array_diff_key(self::TEXT, ['html' => true])]], 'what is written in it'];
        yield 'texts that are no list' => [['version' => 1, 'texts' => 'all'], 'are a list'];
        yield 'two texts over each other' => [['version' => 1, 'texts' => [self::TEXT, [...self::TEXT, 'x' => 20]]], 'overlap'];
        yield 'image too small' => [['version' => 1, 'images' => [$image(['w' => 7])]], 'smallest allowed is 8 × 6'];
        yield 'text over the image' => [
            ['version' => 1, 'texts' => [[...self::TEXT, 'x' => 23, 'w' => 25]], 'images' => [self::IMAGE]],
            'overlap',
        ];
        yield 'two images over each other' => [
            ['version' => 1, 'images' => [self::IMAGE, $image(['id' => 8, 'x' => 20])]],
            'overlap',
        ];
        yield 'the same image twice' => [
            ['version' => 1, 'images' => [self::IMAGE, $image(['x' => 24])]],
            'only once',
        ];
        yield 'an unknown text size' => [['version' => 1, 'title' => [...self::TITLE, 'size' => 'xxl']], 'known sizes'];
        yield 'a position that is no whole number' => [['version' => 1, 'title' => [...self::TITLE, 'x' => '0']], 'whole number "x"'];
        yield 'a focus outside the image' => [['version' => 1, 'images' => [$image(['focusX' => 101])]], 'between 0 and 100'];
        yield 'an image without an id' => [['version' => 1, 'images' => [$image(['id' => 'current'])]], 'needs its id'];
        yield 'images that are no list' => [['version' => 1, 'images' => 'all'], 'are a list'];
    }

    private static function slideText(int $x, int $y, int $width, int $height): SlideText
    {
        return new SlideText(new TextBox(new Area($x, $y, $width, $height), TextSize::NORMAL), '');
    }
}
