<?php

namespace App\Layout;

use App\Enum\TextSize;

/**
 * Where the title or the text of an article stands and how large it is written.
 */
final readonly class TextBox
{
    public function __construct(
        public Area $area,
        public TextSize $size,
    ) {
    }

    /**
     * @return array{x: int, y: int, w: int, h: int, size: string}
     */
    public function toArray(): array
    {
        return [...$this->area->toArray(), 'size' => $this->size->value];
    }
}
