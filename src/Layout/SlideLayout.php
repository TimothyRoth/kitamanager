<?php

namespace App\Layout;

use App\Enum\BoxDistance;
use App\Enum\TextAlign;
use App\Enum\TextSize;

/**
 * How the texts and images of an article are arranged on its slide. The one
 * place that decides whether an arrangement is allowed. A title box exists
 * only on slides arranged before texts took its place; it shows the article's name.
 */
final readonly class SlideLayout
{
    /**
     * Four by two is the finest grid of the raster in which an image is still
     * worth looking at on a TV across the room.
     */
    public const MAX_IMAGES = 8;

    /**
     * One for a heading, one beside each of a few images; more would be too
     * small to read across the room.
     */
    public const MAX_TEXTS = 4;

    /**
     * Width and height in cells. Smaller, a finger could not take hold of the
     * box in the article form and the TV would show less than one line in a
     * heading's size.
     */
    public const SMALLEST_TITLE = [16, 3];
    public const SMALLEST_TEXT = [16, 3];
    public const SMALLEST_IMAGE = [8, 6];

    private const VERSION = 1;

    /**
     * @param list<SlideText> $texts
     * @param list<ImageBox>  $images
     *
     * @throws InvalidLayoutException
     */
    public function __construct(
        public ?TextBox $title,
        public array $texts,
        public array $images,
    ) {
        if (count($images) > self::MAX_IMAGES) {
            throw new InvalidLayoutException(sprintf('A slide takes at most %d images, got %d.', self::MAX_IMAGES, count($images)));
        }
        if (count($texts) > self::MAX_TEXTS) {
            throw new InvalidLayoutException(sprintf('A slide takes at most %d texts, got %d.', self::MAX_TEXTS, count($texts)));
        }

        $this->requireSize('title', $title?->area, self::SMALLEST_TITLE);
        foreach ($texts as $text) {
            $this->requireSize('text', $text->box->area, self::SMALLEST_TEXT);
        }
        foreach ($images as $image) {
            $this->requireSize('image', $image->area, self::SMALLEST_IMAGE);
            if ($image->focusX < 0 || $image->focusX > 100 || $image->focusY < 0 || $image->focusY > 100) {
                throw new InvalidLayoutException(sprintf('The focus of an image lies between 0 and 100, got %d and %d.', $image->focusX, $image->focusY));
            }
        }

        $imageIds = $this->imageIds();
        if (count(array_unique($imageIds)) !== count($imageIds)) {
            throw new InvalidLayoutException('An image stands on a slide only once.');
        }

        $this->requireSeparateAreas();
    }

    /**
     * @param array<mixed> $stored             what toArray() returned, or the same shape sent by the article form
     * @param string|null  $textBesideTheLayout the article's text, which is what its one text says in a layout of the earlier shape
     *
     * @throws InvalidLayoutException
     */
    public static function fromArray(array $stored, ?string $textBesideTheLayout = null): self
    {
        if (self::VERSION !== ($stored['version'] ?? null)) {
            throw new InvalidLayoutException(sprintf('Only layouts of version %d are understood.', self::VERSION));
        }

        $images = $stored['images'] ?? [];
        if (!is_array($images)) {
            throw new InvalidLayoutException('The images of a layout are a list.');
        }

        $texts = $stored['texts'] ?? self::textsOfTheEarlierShape($stored['text'] ?? null, $textBesideTheLayout);
        if (!is_array($texts)) {
            throw new InvalidLayoutException('The texts of a layout are a list.');
        }

        return new self(
            self::textBoxFrom($stored['title'] ?? null),
            array_map(self::slideTextFrom(...), array_values($texts)),
            array_map(self::imageBoxFrom(...), array_values($images)),
        );
    }

    /**
     * The same layout with every text passed through the given function.
     *
     * @param callable(string): string $clean
     */
    public function withTextsCleanedBy(callable $clean): self
    {
        $cleaned = array_map(static fn (SlideText $text) => new SlideText($text->box, $clean($text->html)), $this->texts);

        return new self($this->title, $cleaned, $this->images);
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'version' => self::VERSION,
            'title' => $this->title?->toArray(),
            'texts' => array_map(static fn (SlideText $text) => $text->toArray(), $this->texts),
            'images' => array_map(static fn (ImageBox $image) => $image->toArray(), $this->images),
        ];
    }

    /**
     * @return list<int>
     */
    public function imageIds(): array
    {
        return array_map(static fn (ImageBox $image) => $image->imageId, $this->images);
    }

    /**
     * Layouts stored, and pages opened, before a slide could hold several
     * texts have at most one under "text", and what it says is the article's text.
     *
     * @return list<mixed>
     */
    private static function textsOfTheEarlierShape(mixed $text, ?string $textBesideTheLayout): array
    {
        if (null === $text) {
            return [];
        }

        return [is_array($text) ? [...$text, 'html' => $textBesideTheLayout ?? ''] : $text];
    }

    private static function slideTextFrom(mixed $stored): SlideText
    {
        if (!is_array($stored) || !is_string($stored['html'] ?? null)) {
            throw new InvalidLayoutException('A text needs what is written in it.');
        }

        return new SlideText(self::textBoxFrom($stored), $stored['html']);
    }

    private static function textBoxFrom(mixed $stored): ?TextBox
    {
        if (null === $stored) {
            return null;
        }

        $size = is_array($stored) && is_string($stored['size'] ?? null) ? TextSize::tryFrom($stored['size']) : null;
        if (null === $size) {
            throw new InvalidLayoutException('A title or text needs one of the known sizes.');
        }

        $align = TextAlign::tryFrom($stored['align'] ?? TextAlign::LEFT->value);
        $color = $stored['color'] ?? null;
        if (null === $align || (null !== $color && !is_string($color))) {
            throw new InvalidLayoutException('A title or text stands left, centred or right and has a colour or none.');
        }

        return new TextBox(self::areaFrom($stored), $size, $align, $color);
    }

    private static function imageBoxFrom(mixed $stored): ImageBox
    {
        if (!is_array($stored) || !is_int($stored['id'] ?? null) || !is_bool($stored['fill'] ?? null)
            || !is_int($stored['focusX'] ?? null) || !is_int($stored['focusY'] ?? null)) {
            throw new InvalidLayoutException('An image needs its id, whether it fills its box and its focus.');
        }

        return new ImageBox(self::areaFrom($stored), $stored['id'], $stored['fill'], $stored['focusX'], $stored['focusY']);
    }

    /**
     * @param array<mixed> $stored
     */
    private static function areaFrom(array $stored): Area
    {
        foreach (['x', 'y', 'w', 'h'] as $key) {
            if (!is_int($stored[$key] ?? null)) {
                throw new InvalidLayoutException(sprintf('The area of a box needs the whole number "%s".', $key));
            }
        }

        return new Area($stored['x'], $stored['y'], $stored['w'], $stored['h'], self::distanceFrom($stored['distance'] ?? null));
    }

    /**
     * Layouts saved before the distance could be chosen have the narrow one,
     * and those saved before it could be chosen per side one for every side.
     */
    private static function distanceFrom(mixed $stored): SideDistances
    {
        if (null === $stored) {
            return SideDistances::all(BoxDistance::NARROW);
        }
        if (!is_array($stored)) {
            return SideDistances::all(self::oneDistanceFrom($stored));
        }

        return new SideDistances(
            self::oneDistanceFrom($stored['top'] ?? null),
            self::oneDistanceFrom($stored['right'] ?? null),
            self::oneDistanceFrom($stored['bottom'] ?? null),
            self::oneDistanceFrom($stored['left'] ?? null),
        );
    }

    private static function oneDistanceFrom(mixed $stored): BoxDistance
    {
        $distance = is_string($stored) ? BoxDistance::tryFrom($stored) : null;
        if (null === $distance) {
            throw new InvalidLayoutException('Every side of a box keeps no, a narrow or a wide distance.');
        }

        return $distance;
    }

    /**
     * @param array{int, int} $smallest width and height
     */
    private function requireSize(string $name, ?Area $area, array $smallest): void
    {
        if (null === $area) {
            return;
        }

        if (!$area->isOnTheScreen()) {
            throw new InvalidLayoutException(sprintf('The %s reaches beyond the screen.', $name));
        }

        if (!$area->isAtLeast(...$smallest)) {
            throw new InvalidLayoutException(sprintf(
                'The %s is %d × %d cells, the smallest allowed is %d × %d.',
                $name,
                $area->width,
                $area->height,
                ...$smallest
            ));
        }
    }

    private function requireSeparateAreas(): void
    {
        $areas = [
            ...array_map(static fn (ImageBox $image) => $image->area, $this->images),
            ...array_map(static fn (SlideText $text) => $text->box->area, $this->texts),
        ];
        if (null !== $this->title) {
            $areas[] = $this->title->area;
        }

        foreach ($areas as $index => $area) {
            foreach (array_slice($areas, $index + 1) as $other) {
                if ($area->overlaps($other)) {
                    throw new InvalidLayoutException('Two boxes of the slide overlap.');
                }
            }
        }
    }
}
