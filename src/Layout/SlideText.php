<?php

namespace App\Layout;

/**
 * One text of a slide: where and how it stands, and what is written in it
 * (the editor's HTML, cleaned when the article is saved).
 */
final readonly class SlideText
{
    public function __construct(
        public TextBox $box,
        public string $html,
    ) {
    }

    /**
     * @return array{x: int, y: int, w: int, h: int, distance: array{top: string, right: string, bottom: string, left: string}, size: string, align: string, color: string|null, html: string}
     */
    public function toArray(): array
    {
        return [...$this->box->toArray(), 'html' => $this->html];
    }
}
