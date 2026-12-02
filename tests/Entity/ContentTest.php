<?php

namespace App\Tests\Entity;

use App\Entity\Content;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ContentTest extends TestCase
{
    #[DataProvider('backgroundColors')]
    public function testTextOnABackgroundColorIsDarkOnlyWhereThatIsReadable(string $backgroundColor, bool $needsDarkText): void
    {
        $article = (new Content())->setBackgroundColor($backgroundColor);

        self::assertSame($needsDarkText, $article->hasLightBackground());
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function backgroundColors(): iterable
    {
        yield 'white' => ['#ffffff', true];
        yield 'yellow' => ['#ffd400', true];
        yield 'light grey, upper case' => ['#C0C0C0', true];
        yield 'black' => ['#000000', false];
        yield 'red' => ['#e60005', false];
        yield 'dark blue' => ['#002d55', false];
    }
}
