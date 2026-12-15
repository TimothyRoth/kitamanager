<?php

namespace App\Tests\Controller;

use App\Entity\Content;
use App\Entity\SliderItem;
use App\Entity\User;
use App\Enum\ContentType;
use App\Form\ContentType as ContentFormType;
use App\Service\ImageUploader;
use App\Tests\AppWebTestCase;
use App\Tests\ImageFixturesTrait;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\String\Slugger\SluggerInterface;

/**
 * Content CRUD, validation, bulk delete, and TV cookie linking.
 */
final class ContentLifecycleTest extends AppWebTestCase
{
    use ImageFixturesTrait;

    private KernelBrowser $client;

    private User $kitaA;
    private User $kitaB;

    protected function setUp(): void
    {
        self::ensureKernelShutdown();
        $this->client = static::createClient();

        $this->openFreshDatabase();
        $this->kitaA = $this->makeUser('kita-a', ['ROLE_USER'], '1111');
        $this->kitaB = $this->makeUser('kita-b', ['ROLE_USER'], '2222');
        $this->kitaA->addPublishTarget($this->kitaB);
        $this->em->flush();

        $this->createTempDir();
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();

        parent::tearDown();
    }

    public function testCreateArticleViaFormCreatesSliderItems(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/create-article');

        $form = $crawler->selectButton('Speichern')->form([
            'content[title]' => 'Hallo Kita',
            'content[content]' => 'Artikeltext',
            'content[audienceAll]' => '1',
        ]);

        $this->client->submit($form);
        self::assertResponseRedirects('/management/user#mein-slider');

        $this->em->clear();
        $created = $this->em->getRepository(Content::class)->findOneBy(['title' => 'Hallo Kita']);
        self::assertNotNull($created);
        self::assertSame(ContentType::ARTICLE, $created->getType());
        self::assertTrue($created->isAudienceAll());

        $itemA = $this->em->getRepository(SliderItem::class)->findOneBy([
            'content' => $created,
            'consumer' => $this->em->find(User::class, $this->kitaA->getId()),
        ]);
        $itemB = $this->em->getRepository(SliderItem::class)->findOneBy([
            'content' => $created,
            'consumer' => $this->em->find(User::class, $this->kitaB->getId()),
        ]);
        self::assertNotNull($itemA);
        self::assertNotNull($itemB);
        self::assertNotNull($created->getLayout());
    }

    public function testSavingAnArticleFromTheUploadScriptKeepsTheJumpAndTheMessage(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/create-article');
        $form = $crawler->selectButton('Speichern')->form([
            'content[title]' => 'Hallo Kita',
            'content[content]' => 'Artikeltext',
        ]);

        $this->client->submit($form, [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);

        self::assertResponseStatusCodeSame(204);
        self::assertResponseHeaderSame('X-Redirect-To', '/management/user#mein-slider');
        $this->client->request('GET', '/management/user');
        self::assertSelectorTextContains('.alert-success', 'Artikel erfolgreich erstellt!');
    }

    public function testCreateArticleRequiresATitle(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/create-article');

        $form = $crawler->selectButton('Speichern')->form([
            'content[title]' => '',
            'content[content]' => '',
        ]);

        $this->client->submit($form);
        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'Bitte geben Sie einen Titel an.');
        self::assertNull($this->em->getRepository(Content::class)->findOneBy(['title' => '']));
    }

    public function testPhotoFormRejectsAFileThatIsNoImage(): void
    {
        $notAnImage = $this->tmpDir . '/notes.txt';
        file_put_contents($notAnImage, 'not an image');

        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/create-image');
        $form = $crawler->selectButton('Hochladen')->form();
        $form['content[imageFile][0]']->upload($notAnImage);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-errors', 'Bitte laden Sie ein Foto (JPEG, PNG, GIF) oder ein Dokument (PDF, Word) hoch.');
        self::assertSame(0, $this->em->getRepository(Content::class)->count([]));
    }

    public function testPhotoFormStoresEveryPhotoWithItsSliderEntries(): void
    {
        $this->client->loginUser($this->kitaA);
        $this->submitPhotoForm([$this->makeJpeg('eins.jpg'), $this->makeJpeg('zwei.jpg')]);

        self::assertResponseRedirects('/management/user#mein-slider');
        $this->em->clear();
        $photos = $this->em->getRepository(Content::class)->findAll();
        self::assertCount(2, $photos);
        foreach ($photos as $photo) {
            self::assertSame(ContentType::IMAGE, $photo->getType());
            self::assertCount(2, $this->em->getRepository(SliderItem::class)->findBy(['content' => $photo]));
        }
    }

    public function testPhotoFormStoresAWordDocumentAsAPicture(): void
    {
        $this->client->loginUser($this->kitaA);
        $this->submitPhotoForm([$this->makeRtf('elternbrief.rtf')]);

        self::assertResponseRedirects('/management/user#mein-slider');
        $this->em->clear();
        $stored = $this->em->getRepository(Content::class)->findOneBy([]);
        self::assertSame(ContentType::IMAGE, $stored->getType());
        self::assertStringEndsWith('.jpg', $stored->getImageUrl());
    }

    public function testPictureFieldsOfferDocumentsAndAPreviewOfThem(): void
    {
        $this->client->loginUser($this->kitaA);

        $crawler = $this->client->request('GET', '/management/user/create-image');
        self::assertStringContainsString('.pdf', $crawler->filter('input[type=file]')->attr('accept'));
        self::assertSame('/management/user/upload-preview', $crawler->filter('input[type=file]')->attr('data-upload-preview-url'));
        self::assertSelectorTextContains('label[for=content_imageFile]', 'oder Dokument');

        $crawler = $this->client->request('GET', '/management/user/create-article');
        self::assertStringContainsString('.pdf', $crawler->filter('input[type=file]')->attr('accept'));
        self::assertStringContainsString('oder Dokument', $crawler->filter('[data-slide-editor]')->attr('data-choose-image-label'));

        $this->client->request('GET', '/management/user');
        self::assertSelectorTextContains('.quick-action-primary', 'Fotos & Dokumente');
        $this->client->request('GET', '/management/user/create-image');
        self::assertSelectorTextSame('h1', 'Fotos und Dokumente hinzufügen');
    }

    public function testPictureFieldsOfferNoDocumentsWhereTheConvertersAreMissing(): void
    {
        $this->client->loginUser($this->kitaA);

        $this->whileTheDocumentConvertersAreMissing(function (): void {
            $crawler = $this->client->request('GET', '/management/user/create-image');
            self::assertNull($crawler->filter('input[type=file]')->attr('data-upload-preview-url'));
            self::assertSame('image/*', $crawler->filter('input[type=file]')->attr('accept'));
            self::assertSelectorTextNotContains('form', 'PDF');
            self::assertSelectorTextNotContains('label[for=content_imageFile]', 'Dokument');

            $crawler = $this->client->request('GET', '/management/user/create-article');
            self::assertSame('image/*', $crawler->filter('input[type=file]')->attr('accept'));
            self::assertSelectorTextNotContains('form', 'PDF');
            self::assertStringNotContainsString('Dokument', $crawler->filter('[data-slide-editor]')->attr('data-choose-image-label'));

            $this->client->request('GET', '/management/user');
            self::assertSelectorTextContains('.quick-action-primary', 'Fotos hinzufügen');
        });
    }

    public function testTheAudienceIsChosenInASheetOpenedBesideTheSubmitButton(): void
    {
        $article = $this->publishArticle($this->kitaA, 'Elternabend', [$this->kitaB->getId()]);
        $this->client->loginUser($this->kitaA);

        $this->client->request('GET', '/management/user/create-image');
        self::assertSelectorTextSame('.btn-row > [data-sheet-open=audience] + [type=submit]', 'Hochladen');
        self::assertSelectorExists('dialog[data-sheet=audience] input[name="content[audienceAll]"]');

        $this->client->request('GET', '/management/user/edit-content/' . $article->getId());
        self::assertSelectorTextSame('.btn-row > [data-sheet-open=audience] + [type=submit]', 'Änderungen speichern');
        self::assertSelectorExists('dialog[data-sheet=audience] input[name="content[audience][]"]');
    }

    public function testAKitaWithoutKitasToPublishToIsOfferedNoAudience(): void
    {
        $this->client->loginUser($this->kitaB);

        $this->client->request('GET', '/management/user/create-image');
        self::assertSelectorNotExists('[data-sheet-open=audience]');
        self::assertSelectorNotExists('[name="content[audienceAll]"]');
        self::assertSelectorTextSame('.btn-row > [type=submit]', 'Hochladen');
    }

    public function testArticleFormReportsADocumentThatCannotBeConverted(): void
    {
        $this->client->loginUser($this->kitaA);
        $this->submitArticleWithoutALayout(
            ['content[title]' => 'Elternbrief', 'content[content]' => 'Text'],
            $this->makeDamagedPdf('damaged.pdf'),
        );

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-errors', 'konnte nicht in ein Bild umgewandelt werden');
        self::assertSame(0, $this->em->getRepository(Content::class)->count([]));
    }

    public function testPhotoFormConfirmsHowManyPhotosWereStored(): void
    {
        $this->client->loginUser($this->kitaA);
        $this->submitPhotoForm([$this->makeJpeg('eins.jpg'), $this->makeJpeg('zwei.jpg')]);
        $this->client->followRedirect();

        self::assertSelectorTextContains('.alert-success', '2 Bild(er) erfolgreich hochgeladen! Prüfen Sie die Reihenfolge in „Mein Slider“.');
    }

    public function testPhotoFormReportsAPhotoThatCannotBeStored(): void
    {
        $this->client->loginUser($this->kitaA);
        $logged = $this->whileTheUploadFolderIsBlocked($this->kitaA, fn () => $this->submitPhotoForm([$this->makeJpeg('unstorable.jpg')])
        );

        self::assertResponseRedirects('/management/user/create-image');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', self::IMAGE_NOT_STORED);
        self::assertStringContainsString('Storing an uploaded image failed', $logged);
        self::assertSame(0, $this->em->getRepository(Content::class)->count([]));
    }

    public function testPhotoFormKeepsThePhotosStoredBeforeAFailure(): void
    {
        $container = static::getContainer();
        $container->set(ImageUploader::class, new class($container->getParameter('uploads_directory'), $container->get(SluggerInterface::class), new Filesystem()) extends ImageUploader {
            private int $uploads = 0;

            public function upload(UploadedFile $file, int $userId): string
            {
                if (2 === ++$this->uploads) {
                    throw new \RuntimeException('The disk is full.');
                }

                return parent::upload($file, $userId);
            }
        });
        $this->client->disableReboot();

        $this->client->loginUser($this->kitaA);
        $this->submitPhotoForm([$this->makeJpeg('eins.jpg'), $this->makeJpeg('zwei.jpg'), $this->makeJpeg('drei.jpg')]);

        self::assertResponseRedirects('/management/user#mein-slider');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.alert-danger', self::IMAGE_NOT_STORED);
        $this->em->clear();
        $photos = $this->em->getRepository(Content::class)->findAll();
        self::assertCount(1, $photos);
        self::assertCount(2, $this->em->getRepository(SliderItem::class)->findBy(['content' => $photos[0]]));
    }

    public function testArticleFormReportsAnImageThatCannotBeStored(): void
    {
        $this->client->loginUser($this->kitaA);
        $logged = $this->whileTheUploadFolderIsBlocked($this->kitaA, fn () => $this->submitArticleWithoutALayout(
            ['content[title]' => 'Hallo Kita', 'content[content]' => 'Artikeltext'],
            $this->makeJpeg('unstorable.jpg'),
        ));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-danger', self::IMAGE_NOT_STORED);
        self::assertStringContainsString('Storing an uploaded image failed', $logged);
        self::assertSame(0, $this->em->getRepository(Content::class)->count([]));
    }

    public function testEditFormReportsAnImageThatCannotBeStored(): void
    {
        $article = $this->publishArticle($this->kitaA, 'Bleibt');

        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/edit-content/' . $article->getId());
        $form = $crawler->selectButton('Änderungen speichern')->form(['content[title]' => 'Neu']);
        $form['content[imageFile]']->upload($this->makeJpeg('unstorable.jpg'));

        $logged = $this->whileTheUploadFolderIsBlocked($this->kitaA, fn () => $this->client->submit($form));

        self::assertResponseIsSuccessful();
        self::assertSelectorTextContains('.alert-danger', self::IMAGE_NOT_STORED);
        self::assertStringContainsString('Storing an uploaded image failed', $logged);
        $this->em->clear();
        $unchanged = $this->em->getRepository(Content::class)->find($article->getId());
        self::assertSame('Bleibt', $unchanged->getTitle());
        self::assertSame('/uploads/test.jpg', $unchanged->getImageUrl());
    }

    private const IMAGE_NOT_STORED = 'Beim Speichern des Bildes gab es einen unerwarteten Fehler.';

    /**
     * Sends the article form the way a page does that was opened before
     * articles had layouts: beside one image, or with nothing chosen.
     *
     * @param array<string, string> $fields
     */
    private function submitArticleWithoutALayout(array $fields, ?string $imagePath = null): void
    {
        $crawler = $this->client->request('GET', '/management/user/create-article');
        $form = $crawler->selectButton('Speichern')->form($fields + [
            'content[layout]' => '',
            'content[background]' => ContentFormType::BACKGROUND_IMAGE,
        ]);
        $files = null === $imagePath
            ? []
            : ['content' => ['imageFile' => new UploadedFile($imagePath, basename($imagePath), null, null, true)]];

        $this->client->request('POST', $form->getUri(), $form->getPhpValues(), $files);
    }

    /**
     * @param list<string> $photoPaths
     */
    private function submitPhotoForm(array $photoPaths): void
    {
        $crawler = $this->client->request('GET', '/management/user/create-image');
        $form = $crawler->selectButton('Hochladen')->form();
        $values = $form->getPhpValues();
        $files = ['content' => ['imageFile' => []]];
        foreach ($photoPaths as $photoPath) {
            $files['content']['imageFile'][] = new UploadedFile($photoPath, basename($photoPath), 'image/jpeg', null, true);
        }

        $this->client->request('POST', $form->getUri(), $values, $files);
    }

    public function testEditingAnArticleRequiresATitle(): void
    {
        $article = $this->publishArticle($this->kitaA, 'Bleibt');

        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/edit-content/' . $article->getId());
        $form = $crawler->selectButton('Änderungen speichern')->form(['content[title]' => '']);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        $this->em->clear();
        self::assertSame('Bleibt', $this->em->getRepository(Content::class)->find($article->getId())->getTitle());
    }

    private const UNSAFE_ARTICLE_TEXT = '<h2>Sommerfest</h2><p>Am <strong>Freitag</strong> ab <em>15 Uhr</em></p>'
        . '<ul><li>Kuchen</li></ul><span style="color:red">Rot markiert</span>'
        . '<script>window.pwned=1</script><img src="x" onerror="window.pwned=2">'
        . '<a href="javascript:window.pwned=3">Anmeldung</a>';

    public function testArticleTextKeepsEditorFormattingButNoActiveContent(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/create-article');
        $form = $crawler->selectButton('Speichern')->form([
            'content[title]' => 'Sommerfest',
            'content[content]' => self::UNSAFE_ARTICLE_TEXT,
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects('/management/user#mein-slider');

        $this->em->clear();
        $stored = $this->em->getRepository(Content::class)->findOneBy(['title' => 'Sommerfest'])->getContent();
        self::assertStringContainsString('<h2>Sommerfest</h2>', $stored);
        self::assertStringContainsString('<strong>Freitag</strong>', $stored);
        self::assertStringContainsString('<em>15 Uhr</em>', $stored);
        self::assertStringContainsString('<ul><li>Kuchen</li></ul>', $stored);
        self::assertStringContainsString('Rot markiert', $stored);
        self::assertStringContainsString('Anmeldung', $stored);
        $this->assertNoActiveContent($stored);
    }

    public function testUnsafeArticleTextAlreadyStoredIsCleanedOnTheSlider(): void
    {
        $this->publishArticle($this->kitaA, 'Altbestand')->setContent(self::UNSAFE_ARTICLE_TEXT);
        $this->em->flush();

        $this->client->request('GET', '/slider/kita-a');
        $sliderPage = $this->client->getResponse()->getContent();
        $this->client->request('GET', '/slider/kita-a/content');
        $polledSlides = json_decode($this->client->getResponse()->getContent(), true)['html'];

        foreach ([$sliderPage, $polledSlides] as $html) {
            self::assertStringContainsString('<strong>Freitag</strong>', $html);
            $this->assertNoActiveContent($html);
        }
    }

    public function testUnsafeArticleTextAlreadyStoredIsCleanedInTheEditor(): void
    {
        $article = $this->publishArticle($this->kitaA, 'Altbestand');
        $article->setContent(self::UNSAFE_ARTICLE_TEXT);
        $this->em->flush();

        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/edit-content/' . $article->getId());
        $editorText = $crawler->filter('textarea[name="content[content]"]')->text(null, false);

        self::assertStringContainsString('<strong>Freitag</strong>', $editorText);
        $this->assertNoActiveContent($editorText);
    }

    private function assertNoActiveContent(string $html): void
    {
        self::assertStringNotContainsString('window.pwned', $html);
        self::assertStringNotContainsString('onerror', $html);
        self::assertStringNotContainsString('javascript:', $html);
        self::assertStringNotContainsString('style=', $html);
        self::assertStringNotContainsString('<img src="x"', $html);
    }

    public function testEditingAnArticleReplacesItsTextAndImage(): void
    {
        $article = $this->publishArticle($this->kitaA, 'Alter Titel');
        $uploads = static::getContainer()->getParameter('uploads_directory');
        $oldImage = $uploads . '/' . $this->kitaA->getId() . '/alt.jpg';
        @mkdir(dirname($oldImage), 0777, true);
        copy($this->makeJpeg('alt.jpg'), $oldImage);
        $article->setImageUrl('/uploads/' . $this->kitaA->getId() . '/alt.jpg');
        $this->em->flush();

        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/edit-content/' . $article->getId());
        $form = $crawler->selectButton('Änderungen speichern')->form([
            'content[title]' => 'Neuer Titel',
            'content[content]' => 'Neuer Text',
        ]);
        $form['content[imageFile]']->upload($this->makeJpeg('neu.jpg'));
        $this->client->submit($form);
        self::assertResponseRedirects('/management/user#mein-slider');

        $this->em->clear();
        $edited = $this->em->getRepository(Content::class)->find($article->getId());
        self::assertSame('Neuer Titel', $edited->getTitle());
        self::assertSame('Neuer Text', $edited->getContent());
        self::assertStringContainsString('/neu', $edited->getImageUrl());
        self::assertFileExists($uploads . str_replace('/uploads', '', $edited->getImageUrl()));
        self::assertFileDoesNotExist($oldImage);
    }

    public function testArticleWithABackgroundColorNeedsNoImage(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/create-article');
        $form = $crawler->selectButton('Speichern')->form([
            'content[title]' => 'Ohne Bild',
            'content[content]' => 'Artikeltext',
            'content[background]' => 'color',
            'content[backgroundColor]' => '#FFD400',
            'content[audienceAll]' => '1',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects('/management/user#mein-slider');

        $this->em->clear();
        $created = $this->em->getRepository(Content::class)->findOneBy(['title' => 'Ohne Bild']);
        self::assertSame('#ffd400', $created->getBackgroundColor());
        self::assertNull($created->getImageUrl());
        self::assertCount(2, $this->em->getRepository(SliderItem::class)->findBy(['content' => $created]));
    }

    public function testArticleWithAnImageAsBackgroundStoresNoColor(): void
    {
        $this->client->loginUser($this->kitaA);
        $this->submitArticleWithoutALayout(
            ['content[title]' => 'Mit Bild', 'content[content]' => 'Artikeltext', 'content[backgroundColor]' => '#ffd400'],
            $this->makeJpeg('article.jpg'),
        );
        self::assertResponseRedirects('/management/user#mein-slider');

        $this->em->clear();
        $created = $this->em->getRepository(Content::class)->findOneBy(['title' => 'Mit Bild']);
        self::assertNull($created->getBackgroundColor());
        self::assertNotNull($created->getImageUrl());
    }

    public function testArticleWithNeitherImageNorColorIsRejected(): void
    {
        $this->client->loginUser($this->kitaA);
        $this->submitArticleWithoutALayout(['content[title]' => 'Ohne alles', 'content[content]' => 'Artikeltext']);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-errors', 'Bitte wählen Sie ein Foto oder Dokument aus');
        self::assertSame(0, $this->em->getRepository(Content::class)->count([]));
    }

    public function testArticleWithAnInvalidBackgroundColorIsRejected(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/create-article');
        $form = $crawler->selectButton('Speichern')->form([
            'content[title]' => 'Falsche Farbe',
            'content[content]' => 'Artikeltext',
            'content[background]' => 'color',
        ]);
        $values = $form->getPhpValues();
        $values['content']['backgroundColor'] = 'red; position: fixed';
        $this->client->request('POST', $form->getUri(), $values);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('.form-errors', 'Bitte wählen Sie eine gültige Farbe aus.');
        self::assertSame(0, $this->em->getRepository(Content::class)->count([]));
    }

    public function testSwitchingAnArticleToABackgroundColorRemovesItsImage(): void
    {
        $article = $this->publishArticle($this->kitaA, 'Erst Bild');
        $uploads = static::getContainer()->getParameter('uploads_directory');
        $image = $uploads . '/' . $this->kitaA->getId() . '/bild.jpg';
        @mkdir(dirname($image), 0777, true);
        copy($this->makeJpeg('bild.jpg'), $image);
        $article->setImageUrl('/uploads/' . $this->kitaA->getId() . '/bild.jpg');
        $this->em->flush();

        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/edit-content/' . $article->getId());
        $form = $crawler->selectButton('Änderungen speichern')->form([
            'content[background]' => 'color',
            'content[backgroundColor]' => '#e60005',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects('/management/user#mein-slider');

        $this->em->clear();
        $edited = $this->em->getRepository(Content::class)->find($article->getId());
        self::assertSame('#e60005', $edited->getBackgroundColor());
        self::assertNull($edited->getImageUrl());
        self::assertFileDoesNotExist($image);
    }

    public function testSwitchingAnArticleToAnImageRemovesItsBackgroundColor(): void
    {
        $article = $this->publishArticle($this->kitaA, 'Erst Farbe');
        $article->setImageUrl(null)->setBackgroundColor('#e60005');
        $this->em->flush();

        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/edit-content/' . $article->getId());
        $form = $crawler->selectButton('Änderungen speichern')->form(['content[background]' => 'image']);
        $form['content[imageFile]']->upload($this->makeJpeg('neu.jpg'));
        $this->client->submit($form);
        self::assertResponseRedirects('/management/user#mein-slider');

        $this->em->clear();
        $edited = $this->em->getRepository(Content::class)->find($article->getId());
        self::assertNull($edited->getBackgroundColor());
        self::assertStringContainsString('/neu', $edited->getImageUrl());
    }

    public function testEditingAnArticleKeepsItsBackgroundColor(): void
    {
        $article = $this->publishArticle($this->kitaA, 'Farbe bleibt');
        $article->setImageUrl(null)->setBackgroundColor('#e60005');
        $this->em->flush();

        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/edit-content/' . $article->getId());
        $form = $crawler->selectButton('Änderungen speichern')->form(['content[title]' => 'Neuer Titel']);
        $this->client->submit($form);
        self::assertResponseRedirects('/management/user#mein-slider');

        $this->em->clear();
        $edited = $this->em->getRepository(Content::class)->find($article->getId());
        self::assertSame('Neuer Titel', $edited->getTitle());
        self::assertSame('#e60005', $edited->getBackgroundColor());
    }

    public function testSliderShowsAnArticleWithoutImageOnItsBackgroundColor(): void
    {
        $this->publishArticle($this->kitaA, 'Auf Gelb')->setImageUrl(null)->setBackgroundColor('#ffd400');
        $this->publishArticle($this->kitaA, 'Auf Blau')->setImageUrl(null)->setBackgroundColor('#002d55');
        $this->publishArticle($this->kitaA, 'Mit Bild');
        $this->em->flush();

        $crawler = $this->client->request('GET', '/slider/kita-a');
        $slides = $crawler->filter('.tv-slide');

        self::assertSame('tv-slide tv-slide-article tv-slide-plain tv-slide-on-light is-active', $slides->eq(0)->attr('class'));
        self::assertSame('background-color: #ffd400', $slides->eq(0)->attr('style'));
        self::assertCount(0, $slides->eq(0)->filter('.tv-article-media'));
        self::assertSame('tv-slide tv-slide-article tv-slide-plain', trim($slides->eq(1)->attr('class')));
        self::assertSame('background-color: #002d55', $slides->eq(1)->attr('style'));
        self::assertSame('tv-slide tv-slide-article', trim($slides->eq(2)->attr('class')));
        self::assertNull($slides->eq(2)->attr('style'));
        self::assertCount(1, $slides->eq(2)->filter('.tv-article-media img'));
    }

    public function testPollBringsTheStylesOfAColourArticleToATvThatKeepsItsOldStylesheet(): void
    {
        $this->publishArticle($this->kitaA, 'Auf Gelb')->setImageUrl(null)->setBackgroundColor('#ffd400');
        $this->em->flush();

        $this->client->loginUser($this->kitaA);
        $this->client->request('GET', '/slider/kita-a/content');
        $slides = new Crawler(json_decode($this->client->getResponse()->getContent(), true)['html']);

        $styles = $slides->filter('style')->text();
        self::assertStringContainsString('.tv-slide-plain .tv-article-content', $styles);
        self::assertStringContainsString('.tv-slide-on-light .tv-article-title', $styles);
    }

    public function testArticleTextKeepsCentredAndUnderlinedText(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/create-article');
        $form = $crawler->selectButton('Speichern')->form([
            'content[title]' => 'Zentriert',
            'content[content]' => '<h2 align="center" onclick="window.pwned=1">Fest</h2><p align="center" style="color:red"><u>Freitag</u></p>',
            'content[background]' => 'color',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects('/management/user#mein-slider');

        $this->em->clear();
        $stored = $this->em->getRepository(Content::class)->findOneBy(['title' => 'Zentriert'])->getContent();
        self::assertSame('<h2 align="center">Fest</h2><p align="center"><u>Freitag</u></p>', $stored);
    }

    public function testArticleTitleIsCentredOnTheSliderWhenChosen(): void
    {
        $article = $this->publishArticle($this->kitaA, 'Sommerfest', []);
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/edit-content/' . $article->getId());
        $form = $crawler->selectButton('Änderungen speichern')->form(['content[titleCentered]' => '1']);
        $this->client->submit($form);
        self::assertResponseRedirects();

        $crawler = $this->client->request('GET', '/slider/kita-a');
        self::assertSame('center', $crawler->filter('.tv-article-title')->attr('align'));
    }

    public function testArticleTitleIsLeftAlignedUnlessChosenOtherwise(): void
    {
        $this->publishArticle($this->kitaA, 'Elternabend', []);
        $this->client->loginUser($this->kitaA);

        $crawler = $this->client->request('GET', '/slider/kita-a');
        self::assertNull($crawler->filter('.tv-article-title')->attr('align'));

        $crawler = $this->client->request('GET', '/management/user/create-article');
        $layout = json_decode($crawler->filter('[data-slide-editor]')->attr('data-layout'), true);
        self::assertSame('left', $layout['title']['align']);
    }

    public function testArticleFormSentWithoutATitleAlignmentIsSavedLeftAligned(): void
    {
        $article = $this->publishArticle($this->kitaA, 'Alter Titel');
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/edit-content/' . $article->getId());
        $form = $crawler->selectButton('Änderungen speichern')->form([
            'content[title]' => 'Neuer Titel',
            'content[background]' => 'color',
        ]);
        $form->remove('content[titleCentered]');
        $this->client->submit($form);
        self::assertResponseRedirects('/management/user#mein-slider');

        $this->em->clear();
        $edited = $this->em->getRepository(Content::class)->find($article->getId());
        self::assertSame('Neuer Titel', $edited->getTitle());
        self::assertFalse($edited->isTitleCentered());
    }

    public function testPreviewShowsTheTitleOfAnUnsavedArticleCentred(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('POST', '/management/user/article/preview', ['content' => [
            'title' => 'Entwurf',
            'titleCentered' => '1',
            'background' => 'color',
            'backgroundColor' => '#ffffff',
        ]]);

        self::assertSame('center', $crawler->filter('.tv-article-title')->attr('align'));
    }

    public function testPreviewShowsTheSlideOfAnUnsavedArticle(): void
    {
        $this->client->loginUser($this->kitaA);
        $this->client->request('GET', '/management/user/article/preview');
        self::assertSelectorTextSame('.tv-watermark', 'kita-a');

        $crawler = $this->client->request('POST', '/management/user/article/preview', ['content' => [
            'title' => 'Entwurf',
            'content' => self::UNSAFE_ARTICLE_TEXT,
            'background' => 'color',
            'backgroundColor' => '#ffffff',
        ]]);

        self::assertResponseIsSuccessful();
        self::assertSame('background-color: #ffffff', $crawler->filter('.tv-slide-plain.tv-slide-on-light.is-active')->attr('style'));
        self::assertSelectorTextSame('.tv-article-title', 'Entwurf');
        $text = $crawler->filter('.tv-article-body')->html();
        self::assertStringContainsString('<strong>Freitag</strong>', $text);
        $this->assertNoActiveContent($text);
        self::assertSame(0, $this->em->getRepository(Content::class)->count([]));
    }

    public function testPreviewOfAnArticleWithAnImageLeavesRoomForIt(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('POST', '/management/user/article/preview', ['content' => [
            'title' => 'Entwurf',
            'background' => 'image',
            'backgroundColor' => '#ffffff',
        ]]);

        self::assertCount(1, $crawler->filter('.tv-slide-article .tv-article-media'));
        self::assertCount(0, $crawler->filter('.tv-slide-plain'));
    }

    public function testPastedTextIsReducedToWhatAnArticleMayContain(): void
    {
        $this->client->loginUser($this->kitaA);
        $this->client->request('POST', '/management/user/article/clean-text', ['html' => self::UNSAFE_ARTICLE_TEXT]);

        self::assertResponseIsSuccessful();
        $cleaned = $this->client->getResponse()->getContent();
        self::assertStringContainsString('<ul><li>Kuchen</li></ul>', $cleaned);
        self::assertStringContainsString('Rot markiert', $cleaned);
        $this->assertNoActiveContent($cleaned);
    }

    public function testArticleEditorRequestsNeedALogin(): void
    {
        $this->client->request('GET', '/management/user/article/preview');
        self::assertResponseRedirects('/admin');
        $this->client->request('POST', '/management/user/article/preview', ['content' => ['title' => 'Entwurf']]);
        self::assertResponseRedirects('/admin');
        $this->client->request('POST', '/management/user/article/clean-text', ['html' => '<p>Text</p>']);
        self::assertResponseRedirects('/admin');
        $this->client->request('GET', '/management/user/article/session');
        self::assertResponseRedirects('/admin');
    }

    public function testArticleFormIsToldBeforeItIsSentThatTheUserIsStillLoggedIn(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user/create-article');
        $this->client->request('GET', $crawler->filter('[data-session-url]')->attr('data-session-url'), [], [], [
            'HTTP_X-Requested-With' => 'XMLHttpRequest',
        ]);

        self::assertResponseStatusCodeSame(200);
        self::assertResponseNotHasHeader('X-Redirect-To');
    }

    public function testArticleEditorRequestsOfTheScriptAreNotLedToTheLoginPageWithoutALogin(): void
    {
        $asScript = ['HTTP_X-Requested-With' => 'XMLHttpRequest'];

        $this->client->request('POST', '/management/user/article/preview', ['content' => ['title' => 'Entwurf']], [], $asScript);
        self::assertResponseStatusCodeSame(204);

        $this->client->request('POST', '/management/user/article/clean-text', ['html' => '<p>Text</p>'], [], $asScript);
        self::assertResponseStatusCodeSame(204);

        $this->client->request('GET', '/management/user/article/session', [], [], $asScript);
        self::assertResponseStatusCodeSame(204);
        self::assertResponseHasHeader('X-Redirect-To');
    }

    public function testDeleteContentRemovesRowAndSliderItems(): void
    {
        $content = $this->publishArticle($this->kitaA, 'Zum Löschen', [$this->kitaB->getId()]);
        $contentId = $content->getId();
        $itemIds = array_map(
            static fn (SliderItem $i) => $i->getId(),
            $this->em->getRepository(SliderItem::class)->findBy(['content' => $content])
        );
        self::assertNotEmpty($itemIds);

        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user');
        $form = $crawler->filter(sprintf('form[action$="/management/user/delete-content/%d"]', $contentId))->form();
        $this->client->submit($form);
        self::assertResponseRedirects('/management/user');

        $this->em->clear();
        self::assertNull($this->em->getRepository(Content::class)->find($contentId));
        foreach ($itemIds as $id) {
            self::assertNull($this->em->getRepository(SliderItem::class)->find($id));
        }
    }

    public function testBulkDeleteSkipsUnauthorizedIds(): void
    {
        $own = $this->publishArticle($this->kitaA, 'Eigen');
        $foreign = $this->publishArticle($this->kitaB, 'Fremd');

        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user');
        $token = $crawler->filter('#bulkDeleteForm input[name="_token"]')->attr('value');
        self::assertNotEmpty($token);

        $this->client->request('POST', '/management/content/bulk-delete', [
            '_token' => $token,
            'ids' => [$own->getId(), $foreign->getId()],
        ]);
        self::assertResponseRedirects('/management/user');

        $this->em->clear();
        self::assertNull($this->em->getRepository(Content::class)->find($own->getId()));
        self::assertNotNull($this->em->getRepository(Content::class)->find($foreign->getId()));
    }

    public function testDurationOutOfRangeIsRejected(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user');
        $form = $crawler->selectButton('Dauer speichern')->form([
            'user_duration[durationBetweenSlides]' => 99,
        ]);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);

        $this->em->clear();
        $reloaded = $this->em->getRepository(User::class)->find($this->kitaA->getId());
        self::assertSame(10, $reloaded->getDurationBetweenSlides());
    }

    public function testEmptyDurationIsRejected(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user');
        $form = $crawler->selectButton('Dauer speichern')->form([
            'user_duration[durationBetweenSlides]' => '',
        ]);
        $crawler = $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Die Dauer muss zwischen 1 und 60 Sekunden liegen.', $crawler->filter('.form-errors')->text());

        $this->em->clear();
        $reloaded = $this->em->getRepository(User::class)->find($this->kitaA->getId());
        self::assertSame(10, $reloaded->getDurationBetweenSlides());
    }

    public function testWrongCurrentPasswordIsRejected(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user');
        $form = $crawler->selectButton('Passwort speichern')->form([
            'change_password[currentPassword]' => 'wrong-password',
            'change_password[newPassword]' => 'new-secret',
        ]);
        $this->client->submit($form);

        self::assertResponseStatusCodeSame(422);
        self::assertSelectorTextContains('body', 'aktuelle Passwort');
    }

    public function testChangePasswordSucceedsWithCorrectCurrent(): void
    {
        $this->client->loginUser($this->kitaA);
        $crawler = $this->client->request('GET', '/management/user');
        $form = $crawler->selectButton('Passwort speichern')->form([
            'change_password[currentPassword]' => 'kita-a-secret',
            'change_password[newPassword]' => 'brand-new',
        ]);
        $this->client->submit($form);
        self::assertResponseRedirects('/management/user');

        $this->client->restart();
        $crawler = $this->client->request('GET', '/admin');
        $login = $crawler->selectButton('Anmelden')->form([
            '_username' => 'kita-a',
            '_password' => 'brand-new',
        ]);
        $this->client->submit($login);
        self::assertResponseRedirects('/management/user');
    }

    public function testValidPinCookieAutoRedirectsOnDisplay(): void
    {
        $this->client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('kitamanager_display_pin', '1111'));
        $this->client->request('GET', '/slider/display');

        self::assertResponseRedirects('/slider/kita-a');
    }

    public function testStalePinCookieShowsErrorOnDisplay(): void
    {
        $this->client->getCookieJar()->set(new \Symfony\Component\BrowserKit\Cookie('kitamanager_display_pin', '9999'));
        $this->client->request('GET', '/slider/display');

        self::assertResponseIsSuccessful();
        self::assertSelectorExists('.alert-danger');
        self::assertSelectorTextContains('body', 'PIN');
    }
}
