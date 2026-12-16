<?php

namespace App\Layout;

use App\Entity\Content;
use App\Enum\BoxDistance;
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
     * nothing but text on the colour. The first text of each stands where
     * the title stood and is written as large.
     *
     * @return array<string, array{label: string, layout: array<string, mixed>}>
     */
    public static function all(): array
    {
        return [
            self::IMAGE_BESIDE_TEXT => ['label' => 'Bild links, Text rechts', 'layout' => self::layout(
                self::heading(24, 0, 24, 6),
                self::text(24, 6, 24, 18),
                self::image(0, 0, 24, 24),
            )],
            self::TEXT_ONLY => ['label' => 'Nur Text', 'layout' => self::layout(
                self::heading(0, 0, 48, 6),
                self::text(0, 6, 48, 18),
            )],
            'image-right' => ['label' => 'Text links, Bild rechts', 'layout' => self::layout(
                self::heading(0, 0, 24, 6),
                self::text(0, 6, 24, 18),
                self::image(24, 0, 24, 24),
            )],
            'image-top' => ['label' => 'Bild oben, Text unten', 'layout' => self::layout(
                self::heading(0, 12, 48, 3),
                self::text(0, 15, 48, 9),
                self::image(0, 0, 48, 12),
            )],
            'two-images' => ['label' => 'Zwei Bilder', 'layout' => self::layout(
                self::heading(0, 0, 48, 3),
                self::text(0, 15, 48, 9),
                self::image(0, 3, 24, 12),
                self::image(24, 3, 24, 12),
            )],
            'three-images' => ['label' => 'Drei Bilder', 'layout' => self::layout(
                self::heading(0, 0, 48, 3),
                self::text(0, 15, 48, 9),
                self::image(0, 3, 16, 12),
                self::image(16, 3, 16, 12),
                self::image(32, 3, 16, 12),
            )],
            'four-images' => ['label' => 'Vier Bilder', 'layout' => self::layout(
                self::heading(0, 0, 24, 6),
                self::text(0, 6, 24, 18),
                self::image(24, 0, 12, 12),
                self::image(36, 0, 12, 12),
                self::image(24, 12, 12, 12),
                self::image(36, 12, 12, 12),
            )],
        ];
    }

    /**
     * The arrangement an article form starts with: the article's own, for an
     * article without one the preset that looks like it, with its title in
     * bold in the first text and its text in the second, for a new article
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
        if (null === $article->getTitle()) {
            return $layout;
        }

        $layout['texts'][0]['html'] = '<p><strong>' . htmlspecialchars($article->getTitle()) . '</strong></p>';
        $layout['texts'][1]['html'] = $article->getContent() ?? '';
        if ($article->isTitleCentered()) {
            $layout['texts'][0]['align'] = TextAlign::CENTER->value;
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
     * @param array<string, int|string|null> $heading
     * @param array<string, int|string|null> $text
     * @param array<string, mixed>           ...$images
     *
     * @return array<string, mixed>
     */
    private static function layout(array $heading, array $text, array ...$images): array
    {
        return ['version' => 1, 'title' => null, 'texts' => [$heading, $text], 'images' => $images];
    }

    /**
     * @return array<string, int|string|null>
     */
    private static function heading(int $x, int $y, int $width, int $height): array
    {
        return (new SlideText(new TextBox(new Area($x, $y, $width, $height), TextSize::VERY_LARGE), ''))->toArray();
    }

    /**
     * @return array<string, int|string|null>
     */
    private static function text(int $x, int $y, int $width, int $height): array
    {
        return (new SlideText(new TextBox(new Area($x, $y, $width, $height), TextSize::NORMAL), ''))->toArray();
    }

    /**
     * @return array<string, mixed>
     */
    private static function image(int $x, int $y, int $width, int $height): array
    {
        return [...(new Area($x, $y, $width, $height, SideDistances::all(BoxDistance::NONE)))->toArray(), 'id' => null, 'fill' => true, 'focusX' => 50, 'focusY' => 50];
    }
}
