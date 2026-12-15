<?php

namespace App\Tests\Layout;

use App\Entity\Content;
use App\Layout\LayoutPresets;
use App\Layout\SlideLayout;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class LayoutPresetsTest extends TestCase
{
    /**
     * @param array<string, mixed> $layout
     */
    #[DataProvider('presets')]
    public function testEveryPresetIsAnAllowedLayoutOnceItsPlacesHoldImages(array $layout): void
    {
        foreach (array_keys($layout['images']) as $index) {
            $layout['images'][$index]['id'] = $index + 1;
        }

        self::assertCount(count($layout['images']), SlideLayout::fromArray($layout)->images);
    }

    /**
     * @param array<string, mixed> $layout
     */
    #[DataProvider('presets')]
    public function testEveryPresetSnapsToTheCellsTheEditorMovesBoxesBy(array $layout): void
    {
        foreach (array_filter([$layout['title'], $layout['text'], ...$layout['images']]) as $box) {
            self::assertSame(0, $box['x'] % 4 + $box['w'] % 4 + $box['y'] % 3 + $box['h'] % 3);
        }
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function presets(): iterable
    {
        foreach (LayoutPresets::all() as $key => $preset) {
            yield $key => [$preset['layout']];
        }
    }

    /**
     * @param array<string, mixed> $layout
     */
    #[DataProvider('presets')]
    public function testEveryPresetPutsImagesWithoutDistanceAndTextAtANarrowOne(array $layout): void
    {
        foreach ($layout['images'] as $image) {
            self::assertSame('none', $image['distance']);
        }
        foreach (array_filter([$layout['title'], $layout['text']]) as $text) {
            self::assertSame('narrow', $text['distance']);
        }
    }

    public function testAnArticleBesideItsImageStartsWithTheImageBesideTheText(): void
    {
        $layout = LayoutPresets::startingLayoutOf((new Content())->setImageUrl('/uploads/7/a.jpg'));

        self::assertSame(['x' => 0, 'y' => 0, 'w' => 24, 'h' => 24], array_slice($layout['images'][0], 0, 4));
        self::assertSame(24, $layout['text']['x']);
    }

    public function testAnArticleOnAColourStartsWithNothingButText(): void
    {
        $layout = LayoutPresets::startingLayoutOf((new Content())->setBackgroundColor('#ffd400'));

        self::assertSame([], $layout['images']);
        self::assertSame(48, $layout['text']['w']);
    }

    public function testPlacesWithoutAnImageAreNotSaved(): void
    {
        $layout = LayoutPresets::all()['two-images']['layout'];
        $layout['images'][1]['id'] = 9;

        self::assertSame([9], array_column(LayoutPresets::withoutEmptyPlaces($layout)['images'], 'id'));
    }
}
