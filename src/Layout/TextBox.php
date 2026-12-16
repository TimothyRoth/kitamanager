<?php

namespace App\Layout;

use App\Enum\TextAlign;
use App\Enum\TextSize;

/**
 * Where the title or the text of an article stands, how large it is written,
 * to which side and in which colour. Without a colour it is light or dark,
 * whichever stays readable on the background. Paragraphs of the text that
 * carry an alignment of their own keep it.
 */
final readonly class TextBox
{
    private const COLOR = '/^#[0-9a-f]{6}$/';

    public function __construct(
        public Area $area,
        public TextSize $size,
        public TextAlign $align = TextAlign::LEFT,
        public ?string $color = null,
    ) {
        if (null !== $color && 1 !== preg_match(self::COLOR, $color)) {
            throw new InvalidLayoutException(sprintf('The colour of a title or text is written like "#1a2b3c", got "%s".', $color));
        }
    }

    /**
     * @return array{x: int, y: int, w: int, h: int, distance: array{top: string, right: string, bottom: string, left: string}, size: string, align: string, color: string|null}
     */
    public function toArray(): array
    {
        return [...$this->area->toArray(), 'size' => $this->size->value, 'align' => $this->align->value, 'color' => $this->color];
    }
}
