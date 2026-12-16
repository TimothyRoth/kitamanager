<?php

namespace App\Layout;

use App\Enum\BoxDistance;

/**
 * How far an element keeps from its neighbours and from the edge of the
 * screen, side by side.
 */
final readonly class SideDistances
{
    public function __construct(
        public BoxDistance $top,
        public BoxDistance $right,
        public BoxDistance $bottom,
        public BoxDistance $left,
    ) {
    }

    public static function all(BoxDistance $distance): self
    {
        return new self($distance, $distance, $distance, $distance);
    }

    /**
     * @return array{top: string, right: string, bottom: string, left: string}
     */
    public function toArray(): array
    {
        return ['top' => $this->top->value, 'right' => $this->right->value, 'bottom' => $this->bottom->value, 'left' => $this->left->value];
    }
}
