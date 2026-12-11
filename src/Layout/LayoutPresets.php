<?php

namespace App\Layout;

use App\Entity\Content;
use App\Enum\TextAlign;
use App\Enum\TextSize;

/**
 * The arrangements the article form offers ready-made. An image of a preset
 * is a place for one: its id is null until the form puts an image there.
 */
final class LayoutPresets
{
    public const IMAGE_BESIDE_TEXT = 'image-left';
    public const TEXT_ONLY = 'text-only';

    /**
     * The first two are what every article looked like before articles had
     * layouts: its image on the left half and the text on the right, or
     * nothing but text on the colour.
     *
     * @return array<string, array{label: string, layout: array<string, mixed>}>
     */
    public static function all(): array
    {
        return [
            self::IMAGE_BESIDE_TEXT => ['label' => 'Bild links, Text rechts', 'layout' => self::layout(
                self::text(24, 0, 24, 6),
                self::text(24, 6, 24, 18),
                self::image(0, 0, 24, 24),
            )],
            self::TEXT_ONLY => ['label' => 'Nur Text', 'layout' => self::layout(
                self::text(0, 0, 48, 6),
                self::text(0, 6, 48, 18),
            )],
            'image-right' => ['label' => 'Text links, Bild rechts', 'layout' => self::layout(
                self::text(0, 0, 24, 6),
                self::text(0, 6, 24, 18),
                self::image(24, 0, 24, 24),
            )],
            'image-top' => ['label' => 'Bild oben, Text unten', 'layout' => self::layout(
                self::text(0, 12, 48, 3),
                self::text(0, 15, 48, 9),
                self::image(0, 0, 48, 12),
            )],
            'two-images' => ['label' => 'Zwei Bilder', 'layout' => self::layout(
                self::text(0, 0, 48, 3),
                self::text(0, 15, 48, 9),
                self::image(0, 3, 24, 12),
                self::image(24, 3, 24, 12),
            )],
            'three-images' => ['label' => 'Drei Bilder', 'layout' => self::layout(
                self::text(0, 0, 48, 3),
                self::text(0, 15, 48, 9),
                self::image(0, 3, 16, 12),
                self::image(16, 3, 16, 12),
                self::image(32, 3, 16, 12),
            )],
            'four-images' => ['label' => 'Vier Bilder', 'layout' => self::layout(
                self::text(0, 0, 24, 6),
                self::text(0, 6, 24, 18),
                self::image(24, 0, 12, 12),
                self::image(36, 0, 12, 12),
                self::image(24, 12, 12, 12),
                self::image(36, 12, 12, 12),
            )],
            'image-only' => ['label' => 'Nur ein Bild', 'layout' => self::layout(null, null, self::image(0, 0, 48, 24))],
        ];
    }

    /**
     * The arrangement an article form starts with: the article's own, for an
     * article without one the preset that looks like it, for a new article
     * the image beside the text.
     *
     * @return array<string, mixed>
     */
    public static function startingLayoutOf(Content $article): array
    {
        if (null !== $article->getLayout()) {
            return $article->getLayout()->toArray();
        }

        $isTextOnAColor = null !== $article->getBackgroundColor();
        $layout = self::all()[$isTextOnAColor ? self::TEXT_ONLY : self::IMAGE_BESIDE_TEXT]['layout'];
        if ($article->isTitleCentered()) {
            $layout['title']['align'] = TextAlign::CENTER->value;
        }

        return $layout;
    }

    /**
     * What can be saved of an arrangement: places still waiting for an image are left out.
     *
     * @param array<string, mixed> $layout
     *
     * @return array<string, mixed>
     */
    public static function withoutEmptyPlaces(array $layout): array
    {
        $layout['images'] = array_values(array_filter($layout['images'], static fn (array $image) => null !== $image['id']));

        return $layout;
    }

    /**
     * @param array<string, int|string|null>|null $title
     * @param array<string, int|string|null>|null $text
     * @param array<string, mixed>           ...$images
     *
     * @return array<string, mixed>
     */
    private static function layout(?array $title, ?array $text, array ...$images): array
    {
        return ['version' => 1, 'title' => $title, 'text' => $text, 'images' => $images];
    }

    /**
     * @return array<string, int|string|null>
     */
    private static function text(int $x, int $y, int $width, int $height): array
    {
        return (new TextBox(new Area($x, $y, $width, $height), TextSize::NORMAL))->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    private static function image(int $x, int $y, int $width, int $height): array
    {
        return ['x' => $x, 'y' => $y, 'w' => $width, 'h' => $height, 'id' => null, 'fill' => true, 'focusX' => 50, 'focusY' => 50];
    }
}
