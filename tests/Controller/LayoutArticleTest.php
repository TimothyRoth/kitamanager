<?php

namespace App\Tests\Controller;

use App\Entity\Content;
use App\Entity\User;
use App\Enum\TextAlign;
use App\Enum\TextSize;
use App\Layout\Area;
use App\Layout\SlideLayout;
use App\Layout\SlideText;
use App\Layout\TextBox;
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

    public function testEveryBoxKeepsItsOwnDistanceToItsNeighboursAndTheEdge(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Ausflug', '/uploads/7/ausflug.jpg');
        $layout = $article->getLayout()->toArray();
        $layout['title']['distance'] = 'wide';
        $layout['images'][0]['distance'] = 'none';
        $article->setLayout(SlideLayout::fromArray($layout));
        $this->em->flush();

        $boxes = $this->polledSlides()->filter('.tv-box');

        self::assertSame('left: 2%; top: 3.5556%; width: 96%; height: 5.3889%', $boxes->eq(0)->attr('style'));
        self::assertSame('left: 51%; top: 14.2778%; width: 48%; height: 83.9444%', $boxes->eq(1)->attr('style'));
        self::assertSame('left: 0%; top: 12.5%; width: 50%; height: 87.5%', $boxes->eq(2)->attr('style'));
    }

    public function testEachSideOfABoxKeepsItsOwnDistance(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Ausflug', '/uploads/7/ausflug.jpg');
        $layout = $article->getLayout()->toArray();
        $layout['images'][0]['distance'] = ['top' => 'none', 'right' => 'wide', 'bottom' => 'narrow', 'left' => 'none'];
        $article->setLayout(SlideLayout::fromArray($layout));
        $this->em->flush();

        self::assertSame('left: 0%; top: 12.5%; width: 48%; height: 85.7222%', $this->polledSlides()->filter('.tv-box')->eq(2)->attr('style'));
    }

    public function testDashboardShowsALayoutArticleSmallWithItsImageWhereItStands(): void
    {
        $this->publishLayoutArticle($this->kita, 'Ausflug', '/uploads/7/ausflug.jpg');
        $this->client->loginUser($this->kita);

        $crawler = $this->client->request('GET', '/management/user');

        foreach (['.slide-thumb', '.content-card-thumb'] as $thumb) {
            $image = $crawler->filter($thumb . ' .thumb-box img');
            self::assertSame('/uploads/7/ausflug.jpg', parse_url($image->attr('src'), PHP_URL_PATH));
            self::assertStringContainsString('left: 1%; top: 14.2778%; width: 48%; height: 83.9444%', $image->ancestors()->first()->attr('style'));
            self::assertCount(1, $crawler->filter($thumb . ' .thumb-title'));
            self::assertCount(1, $crawler->filter($thumb . ' .thumb-text'));
            self::assertStringContainsString('is-on-dark', $crawler->filter($thumb)->attr('class'));
        }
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

    public function testTitleAndTextStandOnTheChosenSideInTheChosenColour(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Rechts');
        $article->setLayout(new SlideLayout(
            new TextBox(new Area(0, 0, 48, 3), TextSize::LARGE, TextAlign::RIGHT, '#e60005'),
            [new SlideText(new TextBox(new Area(0, 3, 48, 21), TextSize::NORMAL, TextAlign::CENTER, '#ffd400'), 'Text')],
            [],
        ));
        $this->em->flush();

        $slides = $this->polledSlides();
        $title = $slides->filter('.tv-box .tv-article-title');
        self::assertSame('right', $title->attr('align'));
        self::assertStringContainsString('color: #e60005', $title->attr('style'));
        $text = $slides->filter('.tv-box .tv-article-body.tv-in-own-color');
        self::assertSame('center', $text->attr('align'));
        self::assertStringContainsString('color: #ffd400', $text->attr('style'));
    }

    public function testTitleAndTextStandLeftInAReadableColourUnlessChosenOtherwise(): void
    {
        $this->publishLayoutArticle($this->kita, 'Links');

        $slides = $this->polledSlides();
        self::assertNull($slides->filter('.tv-box .tv-article-title')->attr('align'));
        self::assertStringNotContainsString('color', $slides->filter('.tv-box .tv-article-title')->attr('style'));
        self::assertNull($slides->filter('.tv-box .tv-article-body')->attr('align'));
        self::assertSelectorNotExists('.tv-in-own-color');
    }

    public function testUnsafeTextOfALayoutArticleIsCleanedOnTheSlider(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Unsicher');
        $layout = $article->getLayout()->toArray();
        $layout['texts'][0]['html'] = '<p>Text</p><script>alert(1)</script><img src="x">';
        $article->setLayout(SlideLayout::fromArray($layout));
        $this->em->flush();

        $text = $this->polledSlides()->filter('.tv-box .tv-article-body');

        self::assertSame('<p>Text</p>', trim($text->html()));
    }

    public function testALayoutStoredBeforeSlidesHeldSeveralTextsShowsTheArticlesTextAsBefore(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Ausflug', '/uploads/7/ausflug.jpg');
        $this->polledSlides();
        $slideNow = $this->client->getResponse()->getContent();
        $layout = $article->getLayout()->toArray();
        $earlierShape = [...$layout, 'text' => array_diff_key($layout['texts'][0], ['html' => true])];
        unset($earlierShape['texts']);
        $this->em->getConnection()->executeStatement(
            'UPDATE content SET Layout = ?, Content = ? WHERE id = ?',
            [json_encode($earlierShape), $layout['texts'][0]['html'], $article->getId()],
        );
        $this->em->clear();

        $this->polledSlides();
        self::assertSame($slideNow, $this->client->getResponse()->getContent());
        self::assertSame($layout, $this->em->find(Content::class, $article->getId())->getLayout()->toArray());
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
