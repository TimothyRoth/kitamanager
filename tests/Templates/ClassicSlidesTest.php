<?php

namespace App\Tests\Templates;

use App\Entity\Content;
use App\Entity\SliderItem;
use App\Enum\ContentType;
use App\Tests\AppKernelTestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Twig\Environment;

/**
 * The slides of photos and of articles without a layout reach the TVs exactly
 * as recorded in classic-slides/: TVs are never reloaded and match what they
 * receive against the stylesheet they loaded long ago.
 */
final class ClassicSlidesTest extends AppKernelTestCase
{
    /**
     * @param list<Content> $contents
     */
    #[DataProvider('classicSliders')]
    public function testClassicSlidesKeepTheirMarkup(string $recordedMarkup, array $contents, bool $lazyImages): void
    {
        self::bootKernel();

        $markup = static::getContainer()->get(Environment::class)->render('slider/_slides.html.twig', [
            'items' => array_map(static fn (Content $content) => (new SliderItem())->setContent($content), $contents),
            'lazy_images' => $lazyImages,
        ]);

        self::assertStringEqualsFile(__DIR__ . '/classic-slides/' . $recordedMarkup, $markup);
    }

    /**
     * @return iterable<string, array{string, list<Content>, bool}>
     */
    public static function classicSliders(): iterable
    {
        yield 'photo' => ['photo.html', [self::photo()], false];
        yield 'article beside its image' => ['article-with-image.html', [self::article()], false];
        yield 'article on a dark colour' => [
            'article-on-dark-colour.html',
            [self::article()->setImageUrl(null)->setBackgroundColor('#002d55')],
            false,
        ];
        yield 'article on a light colour with a centred title' => [
            'article-on-light-colour-centred.html',
            [self::article()->setImageUrl(null)->setBackgroundColor('#ffd400')->setTitleCentered(true)],
            false,
        ];
        yield 'only the first slide loads its image at once' => [
            'lazy-images.html',
            [self::photo(), self::article(), self::photo()],
            true,
        ];
        yield 'slider without slides' => ['empty.html', [], false];
    }

    private static function photo(): Content
    {
        return (new Content())
            ->setType(ContentType::IMAGE)
            ->setImageUrl('/uploads/7/sommerfest.jpg')
            ->setLastUpdatedAt(new \DateTimeImmutable('2026-12-01 08:00:00 UTC'));
    }

    private static function article(): Content
    {
        return (new Content())
            ->setType(ContentType::ARTICLE)
            ->setTitle('Elternabend & Basar')
            ->setContent('<h2>Am Dienstag</h2><p align="center">Beginn <strong>19 Uhr</strong></p><script>alert(1)</script>')
            ->setImageUrl('/uploads/7/elternabend.jpg')
            ->setLastUpdatedAt(new \DateTimeImmutable('2026-12-01 08:00:00 UTC'));
    }
}
