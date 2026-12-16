<?php

namespace App\Tests\Controller;

use App\Entity\ArticleImage;
use App\Entity\Content;
use App\Entity\User;
use App\Enum\BoxDistance;
use App\Enum\TextSize;
use App\Layout\SideDistances;
use App\Layout\SlideText;
use App\Layout\Rendition;
use App\Tests\AppWebTestCase;
use App\Tests\ImageFixturesTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Saving an article with a layout: its images are uploaded one by one while
 * the form is open, the form then names them in the layout it sends.
 */
final class ArticleLayoutFormTest extends AppWebTestCase
{
    use ImageFixturesTrait;

    private const TEXT_ONLY = ['version' => 1, 'title' => null, 'texts' => [
        ['x' => 0, 'y' => 0, 'w' => 48, 'h' => 6, 'size' => 'xl', 'html' => '<p><strong>Überschrift</strong></p>'],
        ['x' => 0, 'y' => 6, 'w' => 48, 'h' => 18, 'size' => 'm', 'html' => '<p>Artikeltext</p>'],
    ]];

    private KernelBrowser $client;

    private User $kita;
    private User $otherKita;
    private string $uploads;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();

        $this->openFreshDatabase();
        $this->kita = $this->makeUser('kita-a', ['ROLE_USER'], '1111');
        $this->otherKita = $this->makeUser('kita-b', ['ROLE_USER'], '2222');
        $this->uploads = static::getContainer()->getParameter('uploads_directory');
        $this->createTempDir();
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();

        parent::tearDown();
    }

    public function testAnArticleIsSavedWithTheLayoutItsFormSendsAndTheImagesItNames(): void
    {
        $this->client->loginUser($this->kita);
        $first = $this->uploadImage('eins.jpg');
        $second = $this->uploadImage('zwei.jpg');

        $this->submitNewArticle('Ausflug', self::layoutWithImages($first, $second));
        self::assertResponseRedirects('/management/user#mein-slider');

        $article = $this->storedArticle('Ausflug');
        self::assertSame([$first, $second], $article->getLayout()->imageIds());
        self::assertCount(2, $article->getImages());
        self::assertNull($article->getImageUrl());
        self::assertSame('#ffd400', $article->getBackgroundColor());
        self::assertNotNull($this->sliderItemFor($article, $article->getCreator()));
    }

    public function testAnArticleIsSavedWithEveryTextOfItsLayoutCleanedLikeEveryArticleText(): void
    {
        $this->client->loginUser($this->kita);
        $layout = self::TEXT_ONLY;
        $layout['texts'][1] = ['x' => 0, 'y' => 6, 'w' => 24, 'h' => 18, 'size' => 'm', 'html' => '<p onclick="x()">Links</p><script>alert(1)</script>'];
        $layout['texts'][2] = ['x' => 24, 'y' => 6, 'w' => 24, 'h' => 18, 'size' => 's', 'html' => '<p>Rechts</p>'];

        $this->submitNewArticle('Drei Texte', $layout);
        self::assertResponseRedirects('/management/user#mein-slider');

        $texts = $this->storedArticle('Drei Texte')->getLayout()->texts;
        self::assertSame(['<p><strong>Überschrift</strong></p>', '<p>Links</p>', '<p>Rechts</p>'], array_map(static fn (SlideText $text) => $text->html, $texts));
        self::assertSame(TextSize::SMALL, $texts[2]->box->size);
        $this->client->request('GET', '/slider/kita-a');
        self::assertSame(['Überschrift', 'Links', 'Rechts'], $this->client->getCrawler()->filter('.tv-box .tv-article-body')->each(static fn (Crawler $text) => trim($text->text())));
    }

    public function testAPageOpenedBeforeSlidesHeldSeveralTextsSavesItsOneTextIntoTheLayout(): void
    {
        $this->client->loginUser($this->kita);
        $earlierShape = ['version' => 1, 'title' => ['x' => 0, 'y' => 0, 'w' => 48, 'h' => 4, 'size' => 'l'], 'text' => ['x' => 0, 'y' => 4, 'w' => 48, 'h' => 20, 'size' => 'm']];
        $crawler = $this->client->request('GET', '/management/user/create-article');

        $this->client->submit(self::formWithEarlierFields($crawler->selectButton('Speichern'), ['content[content]'], [
            'content[title]' => 'Alte Seite',
            'content[content]' => '<p>Text der alten Seite</p><script>alert(1)</script>',
            'content[layout]' => json_encode($earlierShape),
        ]));
        self::assertResponseRedirects('/management/user#mein-slider');

        $article = $this->storedArticle('Alte Seite');
        self::assertSame(['<p>Text der alten Seite</p>'], array_map(static fn (SlideText $text) => $text->html, $article->getLayout()->texts));
        self::assertNotNull($article->getLayout()->title);
        self::assertNull($article->getContent());
    }

    public function testASlideWithMoreTextsThanAllowedIsNotSaved(): void
    {
        $this->client->loginUser($this->kita);
        $layout = self::TEXT_ONLY;
        $layout['texts'] = array_map(static fn (int $y) => ['x' => 0, 'y' => $y, 'w' => 48, 'h' => 4, 'size' => 'm', 'html' => ''], [0, 4, 8, 12, 16]);

        $this->submitNewArticle('Fünf Texte', $layout);

        self::assertResponseStatusCodeSame(422);
        self::assertNull($this->em->getRepository(Content::class)->findOneBy(['title' => 'Fünf Texte']));
    }

    public function testAnArticleIsSavedWithTheDistanceEveryBoxKeeps(): void
    {
        $this->client->loginUser($this->kita);
        $layout = self::layoutWithImages($this->uploadImage('eins.jpg'));
        $layout['title']['distance'] = ['top' => 'wide', 'right' => 'none', 'bottom' => 'narrow', 'left' => 'none'];
        $layout['images'][0]['distance'] = 'none';

        $this->submitNewArticle('Ausflug', $layout);

        $saved = $this->storedArticle('Ausflug')->getLayout();
        self::assertEquals(new SideDistances(BoxDistance::WIDE, BoxDistance::NONE, BoxDistance::NARROW, BoxDistance::NONE), $saved->title->area->distance);
        self::assertEquals(SideDistances::all(BoxDistance::NARROW), $saved->texts[0]->box->area->distance);
        self::assertEquals(SideDistances::all(BoxDistance::NONE), $saved->images[0]->area->distance);
    }

    public function testSavingGivesEveryImageTheRenditionItsBoxShowsOnTheTv(): void
    {
        $this->client->loginUser($this->kita);
        $this->submitNewArticle('Ausflug', self::layoutWithImages($this->uploadImage('gross.jpg', null, 1600, 1200)));
        self::assertResponseRedirects('/management/user#mein-slider');

        $rendition = $this->renditionOfFirstImage('Ausflug');
        $image = $this->firstImageOf('Ausflug');
        self::assertTrue($image->hasRendition($rendition));
        self::assertSame([602, 861], [$rendition->shownWidth, $rendition->shownHeight]);
        self::assertSame([602, 861], array_slice(getimagesize($this->fileOf($image->getRenditionUrl())), 0, 2));

        $this->client->request('GET', '/slider/kita-a');
        $img = $this->client->getCrawler()->filter('.tv-slide-layout img');
        self::assertStringStartsWith($image->getRenditionUrl() . '?', $img->attr('src'));
        self::assertSame('left: 0%; top: 0%; width: 100%; height: 100%', $img->attr('style'));
    }

    public function testThePreviewOfTheFormShowsTheStoredFilesWhichTheBoxesAreCutFrom(): void
    {
        $this->client->loginUser($this->kita);
        $layout = self::layoutWithImages($this->uploadImage('gross.jpg', null, 1600, 1200));
        $this->submitNewArticle('Ausflug', $layout);
        $article = $this->storedArticle('Ausflug');

        $slide = $this->previewOf(['content' => [
            'title' => 'Ausflug',
            'backgroundColor' => '#ffd400',
            'layout' => json_encode($layout),
        ]], '?article=' . $article->getId());

        self::assertStringStartsWith($this->firstImageOf('Ausflug')->getImageUrl() . '?', $slide->filter('.tv-slide-layout img')->attr('src'));
    }

    public function testAnArticleStoredWithoutRenditionsShowsItsStoredFilesOnTheTv(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Ausflug', $this->storedJpeg($this->kita->getId(), 'ausflug.jpg', 1600, 1200));
        $frame = $article->getLayout()->images[0]->frameOf(1600, 1200);

        $img = $this->client->request('GET', '/slider/kita-a')->filter('.tv-slide-layout img');

        self::assertStringStartsWith('/uploads/' . $this->kita->getId() . '/ausflug.jpg?', $img->attr('src'));
        self::assertSame(sprintf('left: %s%%; top: %s%%; width: %s%%; height: %s%%', $frame->left, $frame->top, $frame->width, $frame->height), $img->attr('style'));
    }

    public function testMovingABoxKeepsTheRenditionOfItsImage(): void
    {
        $this->client->loginUser($this->kita);
        $layout = self::layoutWithImages($this->uploadImage('gross.jpg', null, 1600, 1200));
        $this->submitNewArticle('Ausflug', $layout);
        $before = $this->firstImageOf('Ausflug')->getRenditionUrl();

        $this->submitEditedArticle($this->storedArticle('Ausflug'), self::withFirstImage($layout, ['x' => 32]));
        self::assertResponseRedirects('/management/user#mein-slider');

        self::assertSame($before, $this->firstImageOf('Ausflug')->getRenditionUrl());
        self::assertNull($this->firstImageOf('Ausflug')->getRetiredRenditionUrl());
    }

    public function testANewCutGetsANewRenditionAndTheReplacedOneStaysForTheTvsThatStillAskForIt(): void
    {
        $this->client->loginUser($this->kita);
        $layout = self::layoutWithImages($this->uploadImage('gross.jpg', null, 1600, 1200));
        $this->submitNewArticle('Ausflug', $layout);
        $first = $this->firstImageOf('Ausflug')->getRenditionUrl();

        $this->submitEditedArticle($this->storedArticle('Ausflug'), self::withFirstImage($layout, ['focusX' => 0]));
        $second = $this->firstImageOf('Ausflug')->getRenditionUrl();
        self::assertNotSame($first, $second);
        self::assertSame($first, $this->firstImageOf('Ausflug')->getRetiredRenditionUrl());
        self::assertFileExists($this->fileOf($first));

        $this->submitEditedArticle($this->storedArticle('Ausflug'), self::withFirstImage($layout, ['focusX' => 100]));
        self::assertSame($second, $this->firstImageOf('Ausflug')->getRetiredRenditionUrl());
        self::assertFileDoesNotExist($this->fileOf($first));
        self::assertFileExists($this->fileOf($second));
        self::assertFileExists($this->fileOf($this->firstImageOf('Ausflug')->getRenditionUrl()));
    }

    public function testAReplacedRenditionIsRemovedWithTheFirstSaveFiveMinutesLater(): void
    {
        $this->client->loginUser($this->kita);
        $layout = self::layoutWithImages($this->uploadImage('gross.jpg', null, 1600, 1200));
        $this->submitNewArticle('Ausflug', $layout);
        $this->submitEditedArticle($this->storedArticle('Ausflug'), self::withFirstImage($layout, ['focusX' => 0]));
        $retired = $this->firstImageOf('Ausflug')->getRetiredRenditionUrl();

        $this->em->getConnection()->executeStatement("UPDATE article_image SET rendition_retired_at = datetime('now', '-4 minutes')");
        $this->submitNewArticle('Elternabend', self::TEXT_ONLY);
        self::assertFileExists($this->fileOf($retired));

        $this->em->getConnection()->executeStatement("UPDATE article_image SET rendition_retired_at = datetime('now', '-6 minutes')");
        $this->submitNewArticle('Laternenfest', self::TEXT_ONLY);
        self::assertFileDoesNotExist($this->fileOf($retired));
        self::assertNull($this->firstImageOf('Ausflug')->getRetiredRenditionUrl());
    }

    public function testDeletingAnArticleRemovesTheStoredFilesAndRenditionsOfItsImages(): void
    {
        $this->client->loginUser($this->kita);
        $layout = self::layoutWithImages($this->uploadImage('gross.jpg', null, 1600, 1200));
        $this->submitNewArticle('Ausflug', $layout);
        $this->submitEditedArticle($this->storedArticle('Ausflug'), self::withFirstImage($layout, ['focusX' => 0]));
        $image = $this->firstImageOf('Ausflug');
        $files = array_map($this->fileOf(...), [$image->getImageUrl(), $image->getRenditionUrl(), $image->getRetiredRenditionUrl()]);

        $this->em->remove($this->storedArticle('Ausflug'));
        $this->em->flush();

        foreach ($files as $file) {
            self::assertFileDoesNotExist($file);
        }
    }

    public function testAnArticleIsNotSavedWhenTheRenditionOfOneOfItsImagesCannotBeMade(): void
    {
        $this->client->loginUser($this->kita);
        $good = $this->uploadImage('gut.jpg', null, 1600, 1200);
        $broken = $this->uploadImage('kaputt.jpg', null, 1600, 1200);
        file_put_contents($this->fileOf($this->em->find(ArticleImage::class, $broken)->getImageUrl()), 'kein Bild');
        $folder = $this->uploads . '/' . $this->kita->getId();
        $filesBefore = scandir($folder);

        $this->submitNewArticle('Ausflug', self::layoutWithImages($good, $broken));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.slide-editor-notes .form-errors', 'Ein Bild des Artikels konnte nicht gelesen werden');
        $this->em->clear();
        self::assertNull($this->em->getRepository(Content::class)->findOneBy(['title' => 'Ausflug']));
        self::assertSame($filesBefore, scandir($folder));
    }

    public function testTheRenditionOfAGifIsAStillPicture(): void
    {
        $this->client->loginUser($this->kita);
        $this->client->request('GET', '/management/user/create-article');
        $this->postImage($this->makeGif('bewegt.gif', 400, 300), 'bewegt.gif');
        $id = json_decode($this->client->getResponse()->getContent(), true)['id'];

        $this->submitNewArticle('Ausflug', self::layoutWithImages($id));
        self::assertResponseRedirects('/management/user#mein-slider');

        self::assertSame('image/gif', getimagesize($this->fileOf($this->firstImageOf('Ausflug')->getImageUrl()))['mime']);
        self::assertSame('image/jpeg', getimagesize($this->fileOf($this->firstImageOf('Ausflug')->getRenditionUrl()))['mime']);
    }

    public function testTheRenditionOfATransparentPngStaysTransparent(): void
    {
        $this->client->loginUser($this->kita);
        $this->client->request('GET', '/management/user/create-article');
        $this->postImage($this->makeTransparentPng('logo.png', 400, 300), 'logo.png');
        $id = json_decode($this->client->getResponse()->getContent(), true)['id'];

        $this->submitNewArticle('Ausflug', self::withFirstImage(self::layoutWithImages($id), ['fill' => false]));
        self::assertResponseRedirects('/management/user#mein-slider');

        $rendition = imagecreatefrompng($this->fileOf($this->firstImageOf('Ausflug')->getRenditionUrl()));
        self::assertSame(127, imagecolorat($rendition, 0, 0) >> 24);
        self::assertSame(0, imagecolorat($rendition, (int) (imagesx($rendition) / 2), (int) (imagesy($rendition) / 2)) >> 24);
    }

    public function testANewArticleStartsWithItsImageBesideTheTextAndIsOfferedTheOtherArrangements(): void
    {
        $this->client->loginUser($this->kita);
        $editor = $this->client->request('GET', '/management/user/create-article')->filter('[data-slide-editor]');

        $layout = json_decode($editor->attr('data-layout'), true);
        self::assertSame(['x' => 0, 'y' => 0, 'w' => 24, 'h' => 24, 'distance' => ['top' => 'none', 'right' => 'none', 'bottom' => 'none', 'left' => 'none'], 'id' => null], array_slice($layout['images'][0], 0, 6));
        self::assertSame('', $editor->attr('data-adopt-url'));
        self::assertSelectorTextContains('[data-slide-preset="image-left"]', 'Bild links, Text rechts');
        self::assertSelectorTextContains('[data-slide-preset="text-only"]', 'Nur Text');
        self::assertSelectorCount(7, '[data-slide-preset]');
    }

    public function testTheArticlePageIsTitledLikeTheDashboardButtonThatOpensIt(): void
    {
        $this->client->loginUser($this->kita);
        $button = $this->client->request('GET', '/management/user')->filter('a[href$="/create-article"] strong');

        $page = $this->client->request('GET', '/management/user/create-article');

        self::assertSame($button->text(), $page->filter('h1')->text());
    }

    public function testANewArticleSentAsThePageShowsItIsSavedWithoutThePlaceThatGotNoImage(): void
    {
        $this->client->loginUser($this->kita);
        $crawler = $this->client->request('GET', '/management/user/create-article');
        $this->client->submit($crawler->selectButton('Speichern')->form([
            'content[title]' => 'Ohne Skript',
        ]));
        self::assertResponseRedirects('/management/user#mein-slider');

        $layout = $this->storedArticle('Ohne Skript')->getLayout();
        self::assertSame([], $layout->images);
        self::assertCount(2, $layout->texts);
    }

    public function testAnArticleWhoseSlideShowsNoTextNeedsNone(): void
    {
        $this->client->loginUser($this->kita);
        $image = $this->uploadImage('plakat.jpg');
        $onlyAnImage = ['version' => 1, 'title' => null, 'texts' => [], 'images' => [
            ['x' => 0, 'y' => 0, 'w' => 48, 'h' => 24, 'id' => $image, 'fill' => false, 'focusX' => 50, 'focusY' => 50],
        ]];

        $this->submitNewArticle('Plakat', $onlyAnImage);
        self::assertResponseRedirects('/management/user#mein-slider');

        self::assertSame([], $this->storedArticle('Plakat')->getLayout()->texts);
    }

    public function testAnArticleThatArrangesItsSlideMayLeaveItsTextEmpty(): void
    {
        $this->client->loginUser($this->kita);

        $layout = self::TEXT_ONLY;
        $layout['texts'][1]['html'] = '';
        $this->submitNewArticle('Leer', $layout);
        self::assertResponseRedirects('/management/user#mein-slider');

        self::assertSame('', $this->storedArticle('Leer')->getLayout()->texts[1]->html);
    }

    public function testAnArticleWithoutALayoutStillNeedsItsText(): void
    {
        $article = $this->makeArticle($this->kita, 'Sommerfest');
        $this->client->loginUser($this->kita);

        $this->submitEditedArticle($article, null, ['content[content]' => '']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-errors', 'Bitte geben Sie einen Inhalt an.');
    }

    public function testAnArticleBesideItsImageKeepsItsOwnFormAndIsOfferedTheLayout(): void
    {
        $article = $this->makeArticle($this->kita, 'Sommerfest');
        $this->client->loginUser($this->kita);

        $crawler = $this->client->request('GET', '/management/user/edit-content/' . $article->getId());
        self::assertSelectorNotExists('[data-slide-editor]');
        self::assertSelectorExists('[data-slide-preview]');
        $link = $crawler->selectLink('Aufteilung frei gestalten')->link();

        $editor = $this->client->click($link)->filter('[data-slide-editor]');
        $layout = json_decode($editor->attr('data-layout'), true);
        self::assertSame(['x' => 0, 'y' => 0, 'w' => 24, 'h' => 24], array_slice($layout['images'][0], 0, 4));
        self::assertSame('/management/user/article-image/of-article/' . $article->getId(), $editor->attr('data-adopt-url'));
        self::assertStringEndsWith('?article=' . $article->getId(), $editor->attr('data-preview-url'));

        self::assertNull($this->storedArticle('Sommerfest')->getLayout());
    }

    public function testAnArticleOnAColourIsOfferedTheLayoutWithNothingButText(): void
    {
        $article = $this->makeArticle($this->kita, 'Elternbrief');
        $article->setImageUrl(null)->setBackgroundColor('#ffd400');
        $this->em->flush();
        $this->client->loginUser($this->kita);

        $editor = $this->client->request('GET', sprintf('/management/user/edit-content/%d?layout=1', $article->getId()))
            ->filter('[data-slide-editor]');

        self::assertSame([], json_decode($editor->attr('data-layout'), true)['images']);
        self::assertSame('', $editor->attr('data-adopt-url'));
        self::assertSame('#ffd400', $this->client->getCrawler()->filter('input[name="content[backgroundColor]"]')->attr('value'));
    }

    public function testAnArticleWithALayoutIsEditedOnTheSlideWithTheLayoutItHas(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Ausflug');
        $this->client->loginUser($this->kita);

        $editor = $this->client->request('GET', '/management/user/edit-content/' . $article->getId())->filter('[data-slide-editor]');

        self::assertSame($article->getLayout()->toArray(), json_decode($editor->attr('data-layout'), true));
        self::assertSame((string) $article->getId(), $editor->attr('data-article-id'));
    }

    public function testAnArticleWithALayoutNeedsNoImage(): void
    {
        $this->client->loginUser($this->kita);

        $this->submitNewArticle('Nur Text', self::TEXT_ONLY);
        self::assertResponseRedirects('/management/user#mein-slider');

        self::assertCount(0, $this->storedArticle('Nur Text')->getImages());
    }

    /**
     * @param callable(self): array<mixed> $layout
     */
    #[DataProvider('layoutsAnArticleMayNotHave')]
    public function testAnArticleIsNotSavedWithALayoutItMayNotHave(callable $layout): void
    {
        $this->client->loginUser($this->kita);

        $this->submitNewArticle('Abgelehnt', $layout($this));

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-errors', 'Die Aufteilung konnte nicht übernommen werden.');
        self::assertNull($this->em->getRepository(Content::class)->findOneBy(['title' => 'Abgelehnt']));
    }

    /**
     * @return iterable<string, array{callable(self): array<mixed>}>
     */
    public static function layoutsAnArticleMayNotHave(): iterable
    {
        yield 'two texts overlap' => [static fn () => [...self::TEXT_ONLY, 'texts' => [...self::TEXT_ONLY['texts'], ['x' => 0, 'y' => 3, 'w' => 48, 'h' => 21, 'size' => 'm', 'html' => '']]]];
        yield 'an image nobody uploaded' => [static fn () => self::layoutWithImages(4711)];
        yield 'an image another Kita uploaded' => [static fn (self $test) => self::layoutWithImages($test->imageWaitingFor($test->otherKita))];
        yield 'an image of another article' => [static fn (self $test) => self::layoutWithImages(
            $test->publishLayoutArticle($test->kita, 'Anderer Artikel')->getImages()->first()->getId()
        )];
        yield 'no layout at all' => [static fn () => ['version' => 1, 'title' => 'oben']];
    }

    public function testALayoutThatIsNoJsonIsRejected(): void
    {
        $this->client->loginUser($this->kita);
        $crawler = $this->client->request('GET', '/management/user/create-article');
        $form = $crawler->selectButton('Speichern')->form(['content[title]' => 'Abgelehnt', 'content[background]' => 'color']);
        $form['content[layout]'] = '{"version": 1,';
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
    }

    public function testEditingALayoutRemovesTheImagesItNoLongerNames(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Ausflug', $this->storedJpeg($this->kita->getId(), 'alt.jpg'));
        $this->client->loginUser($this->kita);
        $new = $this->uploadImage('neu.jpg', $article);

        $this->submitEditedArticle($article, self::layoutWithImages($new));
        self::assertResponseRedirects('/management/user#mein-slider');

        $edited = $this->storedArticle('Ausflug');
        self::assertSame([$new], $edited->getLayout()->imageIds());
        self::assertSame([$new], array_values($edited->getImages()->map(static fn (ArticleImage $image) => $image->getId())->toArray()));
        self::assertSame(1, $this->em->getRepository(ArticleImage::class)->count([]));
        self::assertFileDoesNotExist($this->uploads . '/' . $this->kita->getId() . '/alt.jpg');
    }

    public function testAnArticleFormSentWithoutALayoutKeepsTheLayoutAndItsColour(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Ausflug', $this->storedJpeg($this->kita->getId(), 'ausflug.jpg', 1600, 1200));
        $layout = $article->getLayout()->toArray();
        $this->client->loginUser($this->kita);

        $this->submitEditedArticle($article, null, ['content[title]' => 'Ausflug in den Zoo', 'content[backgroundColor]' => '#e60005']);
        self::assertResponseRedirects('/management/user#mein-slider');

        $edited = $this->storedArticle('Ausflug in den Zoo');
        self::assertSame($layout, $edited->getLayout()->toArray());
        self::assertSame('#e60005', $edited->getBackgroundColor());
        self::assertCount(1, $edited->getImages());
    }

    public function testAnArticleBesideItsImageStaysAsItIsWhenOnlyItsTextChanges(): void
    {
        $article = $this->publishArticle($this->kita, 'Elternabend');
        $article->setImageUrl($this->storedJpeg($this->kita->getId(), 'elternabend.jpg'));
        $this->em->flush();
        $this->client->loginUser($this->kita);

        $this->submitEditedArticle($article, null, ['content[content]' => 'Beginn 19 Uhr']);
        self::assertResponseRedirects('/management/user#mein-slider');

        $edited = $this->storedArticle('Elternabend');
        self::assertNull($edited->getLayout());
        self::assertNull($edited->getBackgroundColor());
        self::assertFileExists($this->uploads . '/' . $this->kita->getId() . '/elternabend.jpg');
    }

    public function testAnArticleBesideItsImageTakesThatImageIntoItsLayout(): void
    {
        $article = $this->publishArticle($this->kita, 'Elternabend');
        $article->setImageUrl($this->storedJpeg($this->kita->getId(), 'elternabend.jpg'));
        $this->em->flush();
        $this->client->loginUser($this->kita);

        $copy = $this->adoptImageOf($article);
        self::assertResponseIsSuccessful();
        $this->submitEditedArticle($article, self::layoutWithImages($copy));
        self::assertResponseRedirects('/management/user#mein-slider');

        $edited = $this->storedArticle('Elternabend');
        self::assertNull($edited->getImageUrl());
        self::assertSame('#ffd400', $edited->getBackgroundColor());
        self::assertFileDoesNotExist($this->uploads . '/' . $this->kita->getId() . '/elternabend.jpg');
        $copyPath = $this->uploads . substr($edited->getImages()->first()->getImageUrl(), strlen('/uploads'));
        self::assertFileExists($copyPath);

        $this->em->remove($edited);
        $this->em->flush();
        self::assertFileDoesNotExist($copyPath);
    }

    public function testAnImageForALayoutIsStoredNoLargerThanAPhoto(): void
    {
        $this->client->loginUser($this->kita);

        $id = $this->uploadImage('gross.jpg', null, 4800, 2400);

        $image = $this->em->find(ArticleImage::class, $id);
        self::assertSame([3840, 1920], [$image->getWidth(), $image->getHeight()]);
        self::assertSame([3840, 1920], array_slice(getimagesize($this->uploads . substr($image->getImageUrl(), strlen('/uploads'))), 0, 2));
        self::assertNull($image->getContent());
    }

    public function testAnImageThatIsNoImageIsRefused(): void
    {
        $this->client->loginUser($this->kita);
        file_put_contents($this->tmpDir . '/notiz.txt', 'kein Bild');
        $this->client->request('GET', '/management/user/create-article');

        $this->postImage($this->tmpDir . '/notiz.txt', 'notiz.txt');

        self::assertResponseStatusCodeSame(422);
        self::assertFalse(json_decode($this->client->getResponse()->getContent(), true)['ok']);
        self::assertSame(0, $this->em->getRepository(ArticleImage::class)->count([]));
    }

    public function testAnImageIsNotTakenWithoutTheTokenOfTheArticleForm(): void
    {
        $this->client->loginUser($this->kita);
        $this->client->request('GET', '/management/user/create-article');

        $this->postImage($this->makeJpeg('eins.jpg'), 'eins.jpg', ['_token' => 'falsch']);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(0, $this->em->getRepository(ArticleImage::class)->count([]));
    }

    public function testAnImageIsNotTakenWithoutALogin(): void
    {
        $this->client->request('POST', '/management/user/article-image');

        self::assertResponseRedirects('/admin');
    }

    public function testImagesUploadedForAnArticleNeverSavedAreRemovedWithTheNextUpload(): void
    {
        $this->client->loginUser($this->kita);
        $abandoned = $this->uploadImage('vorgestern.jpg');
        $recent = $this->uploadImage('heute.jpg');
        $abandonedFile = $this->uploads . substr($this->em->find(ArticleImage::class, $abandoned)->getImageUrl(), strlen('/uploads'));
        $this->em->getConnection()->executeStatement(
            'UPDATE article_image SET created_at = :twoDaysAgo WHERE id = :id',
            ['twoDaysAgo' => (new \DateTimeImmutable('-2 days'))->format('Y-m-d H:i:s'), 'id' => $abandoned]
        );

        $this->uploadImage('neu.jpg');

        $this->em->clear();
        self::assertNull($this->em->find(ArticleImage::class, $abandoned));
        self::assertNotNull($this->em->find(ArticleImage::class, $recent));
        self::assertFileDoesNotExist($abandonedFile);
    }

    public function testTheAdminAddsAnImageToTheArticleOfAKitaAsThatKita(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Ausflug');
        $this->client->loginUser($this->makeUser('admin', ['ROLE_ADMIN']));

        $id = $this->uploadImage('vom-admin.jpg', $article);

        $image = $this->em->find(ArticleImage::class, $id);
        self::assertSame($this->kita->getId(), $image->getOwner()->getId());
        self::assertStringStartsWith('/uploads/' . $this->kita->getId() . '/', $image->getImageUrl());
    }

    public function testAKitaAddsNoImageToTheArticleOfAnotherKita(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Ausflug');
        $this->client->loginUser($this->otherKita);
        $this->client->request('GET', '/management/user/create-article');

        $this->postImage($this->makeJpeg('fremd.jpg'), 'fremd.jpg', ['article' => $article->getId()]);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(1, $this->em->getRepository(ArticleImage::class)->count([]));
    }

    public function testAKitaTakesNoImageFromTheArticleOfAnotherKita(): void
    {
        $article = $this->publishArticle($this->kita, 'Elternabend');
        $this->client->loginUser($this->otherKita);

        $this->adoptImageOf($article);

        self::assertResponseStatusCodeSame(403);
        self::assertSame(0, $this->em->getRepository(ArticleImage::class)->count([]));
    }

    public function testOnAMachineWithoutTheConvertersAnArticleTakesPhotosAndRefusesADocument(): void
    {
        $this->client->loginUser($this->kita);

        $this->whileTheDocumentConvertersAreMissing(function (): void {
            $photo = $this->uploadImage('ausflug.jpg');

            $this->client->request('GET', '/management/user/create-article');
            $this->postImage($this->makePdf('flyer.pdf'), 'flyer.pdf');
            self::assertResponseStatusCodeSame(422);
            self::assertSame(
                'Bitte laden Sie ein gültiges Foto hoch (JPEG, PNG, GIF).',
                json_decode($this->client->getResponse()->getContent(), true)['error'],
            );

            $this->submitNewArticle('Ausflug', self::layoutWithImages($photo));
            self::assertResponseRedirects('/management/user#mein-slider');

            $this->client->request('GET', '/management/user');
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('.content-card-thumb .thumb-box img');

            $this->client->request('GET', '/slider/' . $this->kita->getSlug());
            self::assertResponseIsSuccessful();
            self::assertSelectorExists('.tv-slide-layout .tv-box img');
        });

        self::assertSame(1, $this->em->getRepository(ArticleImage::class)->count([]));
    }

    public function testAnArticleWhoseImageFileIsGoneSaysThatItsImageWasNotStored(): void
    {
        $article = $this->publishArticle($this->kita, 'Elternabend');
        $this->client->loginUser($this->kita);

        $this->adoptImageOf($article);

        self::assertResponseStatusCodeSame(500);
        self::assertSame(
            'Beim Speichern des Bildes gab es einen unerwarteten Fehler.',
            json_decode($this->client->getResponse()->getContent(), true)['error'],
        );
        self::assertSame(0, $this->em->getRepository(ArticleImage::class)->count([]));
    }

    public function testPreviewShowsTheLayoutOfAnUnsavedArticleWithItsImages(): void
    {
        $this->client->loginUser($this->kita);
        $image = $this->uploadImage('eins.jpg');

        $slide = $this->previewOf(['content' => [
            'title' => 'Ausflug',
            'backgroundColor' => '#ffd400',
            'layout' => json_encode(self::layoutWithImages($image)),
        ]]);

        self::assertSame('tv-slide tv-slide-layout tv-slide-on-light is-active', trim($slide->filter('.tv-slide')->attr('class')));
        self::assertCount(3, $slide->filter('.tv-box'));
        self::assertStringContainsString('/eins', $slide->filter('.tv-box img')->attr('src'));
        self::assertNull($this->em->getRepository(Content::class)->findOneBy(['title' => 'Ausflug']));
    }

    public function testPreviewOfAStoredArticleShowsItsImagesAndChangesNothing(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Ausflug', '/uploads/7/ausflug.jpg');
        $this->client->loginUser($this->kita);

        $slide = $this->previewOf(
            ['content' => ['title' => 'Neuer Titel', 'layout' => json_encode(self::TEXT_ONLY)]],
            '?article=' . $article->getId()
        );

        self::assertCount(2, $slide->filter('.tv-box'));
        self::assertCount(0, $slide->filter('.tv-box img'));
        $stored = $this->storedArticle('Ausflug');
        self::assertCount(1, $stored->getLayout()->images);
        self::assertCount(1, $stored->getImages());
    }

    public function testPreviewOfAnotherKitasArticleIsRefused(): void
    {
        $article = $this->publishLayoutArticle($this->kita, 'Ausflug');
        $this->client->loginUser($this->otherKita);

        $this->client->request('POST', '/management/user/article/preview?article=' . $article->getId(), ['content' => ['title' => 'x']]);

        self::assertResponseStatusCodeSame(403);
    }

    /**
     * @return array<mixed> title on top, text on the left, the images side by side on the right
     */
    private static function layoutWithImages(int ...$imageIds): array
    {
        $layout = [
            'version' => 1,
            'title' => ['x' => 0, 'y' => 0, 'w' => 48, 'h' => 4, 'size' => 'l'],
            'texts' => [['x' => 0, 'y' => 4, 'w' => 16, 'h' => 20, 'size' => 'm', 'html' => '<p>Artikeltext</p>']],
            'images' => [],
        ];
        foreach ($imageIds as $index => $id) {
            $layout['images'][] = ['x' => 16 + 16 * $index, 'y' => 4, 'w' => 16, 'h' => 20, 'id' => $id, 'fill' => true, 'focusX' => 50, 'focusY' => 50];
        }

        return $layout;
    }

    /**
     * @param array<mixed>          $layout
     * @param array<string, string> $fields
     */
    private function submitNewArticle(string $title, array $layout, array $fields = []): void
    {
        $crawler = $this->client->request('GET', '/management/user/create-article');
        $form = $crawler->selectButton('Speichern')->form($fields + [
            'content[title]' => $title,
            'content[backgroundColor]' => '#ffd400',
            'content[layout]' => json_encode($layout),
        ]);
        $this->client->submit($form);
    }

    /**
     * @param array<mixed>|null         $layout null leaves the field empty, as a form does whose arrangement was not touched
     * @param array<string, string> $fields
     */
    private function submitEditedArticle(Content $article, ?array $layout, array $fields = []): void
    {
        $crawler = $this->client->request('GET', '/management/user/edit-content/' . $article->getId());
        $form = $crawler->selectButton('Änderungen speichern')->form([
            'content[backgroundColor]' => '#ffd400',
            'content[layout]' => null === $layout ? '' : json_encode($layout),
            ...$fields,
        ]);
        $this->client->submit($form);
    }

    /**
     * The rendition the first image of the stored article needs for its box.
     */
    private function renditionOfFirstImage(string $title): Rendition
    {
        $article = $this->storedArticle($title);
        $box = $article->getLayout()->images[0];
        $image = $article->imageWithId($box->imageId);

        return $box->renditionOf($image->getWidth(), $image->getHeight());
    }

    private function firstImageOf(string $title): ArticleImage
    {
        $article = $this->storedArticle($title);

        return $article->imageWithId($article->getLayout()->images[0]->imageId);
    }

    private function fileOf(string $url): string
    {
        return $this->uploads . substr($url, strlen('/uploads'));
    }

    /**
     * @param array<mixed> $layout
     *
     * @return array<mixed> the layout with its first image changed
     */
    private static function withFirstImage(array $layout, array $changes): array
    {
        $layout['images'][0] = [...$layout['images'][0], ...$changes];

        return $layout;
    }

    private function storedArticle(string $title): Content
    {
        $this->em->clear();
        $article = $this->em->getRepository(Content::class)->findOneBy(['title' => $title]);
        self::assertNotNull($article);

        return $article;
    }

    /**
     * @return int the id of the stored image
     */
    private function uploadImage(string $name, ?Content $article = null, int $width = 120, int $height = 80): int
    {
        $this->client->request('GET', '/management/user/create-article');
        $this->postImage($this->makeJpeg($name, $width, $height), $name, null === $article ? [] : ['article' => $article->getId()]);
        self::assertResponseIsSuccessful();

        return json_decode($this->client->getResponse()->getContent(), true)['id'];
    }

    /**
     * Needs an article form requested before: the token comes from the page last loaded.
     *
     * @param array<string, mixed> $fields
     */
    private function postImage(string $path, string $name, array $fields = []): void
    {
        $token = $this->client->getCrawler()->filter('[data-image-upload-token]')->attr('data-image-upload-token');

        $this->client->request(
            'POST',
            '/management/user/article-image',
            ['_token' => $token, ...$fields],
            ['image' => new UploadedFile($path, $name, null, null, true)]
        );
    }

    /**
     * @return int the id of the copy, 0 when the request was refused
     */
    private function adoptImageOf(Content $article): int
    {
        $token = $this->client->request('GET', '/management/user/create-article')
            ->filter('[data-image-upload-token]')->attr('data-image-upload-token');
        $this->client->request('POST', '/management/user/article-image/of-article/' . $article->getId(), ['_token' => $token]);

        return json_decode($this->client->getResponse()->getContent(), true)['id'] ?? 0;
    }

    /**
     * A pending image of the given Kita, as if that Kita had an article form open.
     */
    public function imageWaitingFor(User $owner): int
    {
        $image = new ArticleImage($this->em->find(User::class, $owner->getId()), '/uploads/fremd.jpg', 120, 80);
        $this->em->persist($image);
        $this->em->flush();

        return $image->getId();
    }

    /**
     * @param array<string, mixed> $fields
     */
    private function previewOf(array $fields, string $query = ''): Crawler
    {
        $this->client->request('POST', '/management/user/article/preview' . $query, $fields);
        self::assertResponseIsSuccessful();

        return new Crawler($this->client->getResponse()->getContent());
    }
}
