<?php

namespace App\Tests\Controller;

use App\Entity\Content;
use App\Entity\User;
use App\Tests\AppWebTestCase;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * Articles that arrange title, text and images on their slide themselves.
 */
final class LayoutArticleTest extends AppWebTestCase
{
    private KernelBrowser $client;

    private User $kita;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();

        $this->openFreshDatabase();
        $this->kita = $this->makeUser('kita-a', ['ROLE_USER'], '1111');
    }

    public function testSliderShowsEveryBoxOfALayoutWhereTheLayoutPutsIt(): void
    {
        $this->publishLayoutArticle($this->kita, 'Ausflug', '/uploads/7/ausflug.jpg');

        $slide = $this->polledSlides()->filter('.tv-slide');

        self::assertSame('tv-slide tv-slide-layout is-active', trim($slide->attr('class')));
        self::assertSame('background-color: #002d55', $slide->attr('style'));

        $boxes = $slide->filter('.tv-box');
        self::assertCount(3, $boxes);
        self::assertSame('left: 1%; top: 1.7778%; width: 98%; height: 8.9444%', $boxes->eq(0)->attr('style'));
        self::assertSame('Ausflug', $boxes->eq(0)->filter('.tv-article-title')->text());
        self::assertSame('font-size: 6.5vh', $boxes->eq(0)->filter('.tv-article-title')->attr('style'));
        self::assertSame('left: 51%; top: 14.2778%; width: 48%; height: 83.9444%', $boxes->eq(1)->attr('style'));
        self::assertSame('Body of Ausflug', $boxes->eq(1)->filter('.tv-article-body')->text());
        self::assertSame('font-size: 3vh', $boxes->eq(1)->filter('.tv-article-body')->attr('style'));
        self::assertSame('left: 1%; top: 14.2778%; width: 48%; height: 83.9444%', $boxes->eq(2)->attr('style'));
    }

    public function testAnImageThatFillsItsBoxIsCutOffOnBothSidesAlike(): void
    {
        $this->publishLayoutArticle($this->kita, 'Ausflug', '/uploads/7/ausflug.jpg');

        $image = $this->polledSlides()->filter('.tv-box img');

        // 1600 × 1200 in a box that is 1.0165 times as wide as it is high
        self::assertSame('/uploads/7/ausflug.jpg?v=test', $image->attr('src'));
        self::assertSame('left: -15.5815%; top: 0%; width: 131.1631%; height: 100%', $image->attr('style'));
    }

    public function testTextOfALayoutArticleOnALightColourIsDark(): void
    {
        $this->publishLayoutArticle($this->kita, 'Auf Gelb')->setBackgroundColor('#ffd400');
        $this->em->flush();

        $slide = $this->polledSlides()->filter('.tv-slide');

        self::assertSame('tv-slide tv-slide-layout tv-slide-on-light is-active', trim($slide->attr('class')));
    }

    public function testTheTitleOfALayoutArticleIsCentredWhenChosen(): void
    {
        $this->publishLayoutArticle($this->kita, 'Mittig')->setTitleCentered(true);
        $this->em->flush();

        self::assertSame('center', $this->polledSlides()->filter('.tv-box .tv-article-title')->attr('align'));
    }

    public function testUnsafeTextOfALayoutArticleIsCleanedOnTheSlider(): void
    {
        $this->publishLayoutArticle($this->kita, 'Unsicher')->setContent('<p>Text</p><script>alert(1)</script><img src="x">');
        $this->em->flush();

        $text = $this->polledSlides()->filter('.tv-box .tv-article-body');

        self::assertSame('<p>Text</p>', trim($text->html()));
    }

    public function testPollBringsTheStylesOfALayoutArticleToATvThatKeepsItsOldStylesheet(): void
    {
        $this->publishLayoutArticle($this->kita, 'Ausflug');

        $styles = $this->polledSlides()->filter('style')->eq(1)->text();

        self::assertStringContainsString('.tv-box {', $styles);
        self::assertStringContainsString('.tv-slide-layout.tv-slide-on-light .tv-article-body', $styles);
    }

    public function testAnImageOfALaterSlideIsLoadedOnlyWhenTheTvAsksForThat(): void
    {
        $this->publishArticle($this->kita, 'Zuerst');
        $this->publishLayoutArticle($this->kita, 'Danach', '/uploads/7/ausflug.jpg');

        $lazy = $this->polledSlides('?lazy=1')->filter('.tv-slide-layout img');
        $eager = $this->polledSlides()->filter('.tv-slide-layout img');

        self::assertNull($lazy->attr('src'));
        self::assertSame('/uploads/7/ausflug.jpg?v=test', $lazy->attr('data-src'));
        self::assertSame('/uploads/7/ausflug.jpg?v=test', $eager->attr('src'));
    }

    public function testDeletingALayoutArticleRemovesTheRowsOfItsImages(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Ausflug');
        $this->em->clear();

        $this->em->remove($this->em->find(Content::class, $article->getId()));
        $this->em->flush();

        self::assertSame(0, (int) $this->em->getConnection()->fetchOne('SELECT COUNT(*) FROM article_image'));
    }

    private function polledSlides(string $query = ''): Crawler
    {
        $this->client->loginUser($this->em->find(User::class, $this->kita->getId()));
        $this->client->request('GET', '/slider/kita-a/content' . $query);

        return new Crawler(json_decode($this->client->getResponse()->getContent(), true)['html']);
    }
}
