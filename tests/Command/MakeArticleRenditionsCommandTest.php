<?php

namespace App\Tests\Command;

use App\Entity\ArticleImage;
use App\Layout\SlideLayout;
use App\Tests\AppKernelTestCase;
use App\Tests\ImageFixturesTrait;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class MakeArticleRenditionsCommandTest extends AppKernelTestCase
{
    use ImageFixturesTrait;

    private string $uploads;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->openFreshDatabase();
        $this->uploads = static::getContainer()->getParameter('uploads_directory');
        $this->createTempDir();
    }

    protected function tearDown(): void
    {
        $this->removeTempDir();

        parent::tearDown();
    }

    public function testArticlesSavedBeforeRenditionsGetThemOnce(): void
    {
        $kita = $this->makeUser('kita-a');
        $article = $this->publishLayoutArticle($kita, 'Ausflug', $this->storedJpeg($kita->getId(), 'ausflug.jpg', 1600, 1200));
        $image = $article->getImages()->first();

        self::assertSame(Command::SUCCESS, $this->commandTester()->execute([]));
        $this->em->refresh($image);
        $rendition = $image->getRenditionUrl();
        self::assertNotNull($rendition);
        self::assertFileExists($this->uploads . substr($rendition, strlen('/uploads')));

        self::assertSame(Command::SUCCESS, $this->commandTester()->execute([]));
        $this->em->refresh($image);
        self::assertSame($rendition, $image->getRenditionUrl());
        self::assertNull($image->getRetiredRenditionUrl());
    }

    public function testAnArticleWhoseFileCannotBeReadIsNamedAndTheOthersStillGetTheirRenditions(): void
    {
        $kita = $this->makeUser('kita-a');
        $broken = $this->publishLayoutArticle($kita, 'Kaputt', '/uploads/' . $kita->getId() . '/fehlt.jpg');
        $article = $this->publishLayoutArticle($kita, 'Ausflug', $this->storedJpeg($kita->getId(), 'ausflug.jpg', 1600, 1200));

        $tester = $this->commandTester();

        self::assertSame(Command::FAILURE, $tester->execute([]));
        self::assertStringContainsString(sprintf('Article %d "Kaputt"', $broken->getId()), $tester->getDisplay());
        $this->em->clear();
        self::assertNotNull($this->em->find(ArticleImage::class, $article->getImages()->first()->getId())->getRenditionUrl());
        self::assertNull($this->em->find(ArticleImage::class, $broken->getImages()->first()->getId())->getRenditionUrl());
    }

    public function testAnArticleWithOneImageThatCannotBeReadKeepsAllItsImagesWithoutRenditions(): void
    {
        $kita = $this->makeUser('kita-a');
        $article = $this->publishLayoutArticle($kita, 'Halb kaputt', $this->storedJpeg($kita->getId(), 'gut.jpg', 1600, 1200));
        $missing = new ArticleImage($kita, '/uploads/' . $kita->getId() . '/fehlt.jpg', 1600, 1200);
        $article->addImage($missing);
        $this->em->flush();
        $layout = $article->getLayout()->toArray();
        $layout['images'][] = [...$layout['images'][0], 'x' => 24, 'y' => 3, 'w' => 24, 'h' => 21, 'id' => $missing->getId()];
        $layout['text'] = null;
        $article->setLayout(SlideLayout::fromArray($layout));
        $this->em->flush();
        $this->publishLayoutArticle($kita, 'Danach', $this->storedJpeg($kita->getId(), 'danach.jpg', 1600, 1200));

        self::assertSame(Command::FAILURE, $this->commandTester()->execute([]));

        $this->em->clear();
        $good = $this->em->find(ArticleImage::class, $article->getLayout()->images[0]->imageId);
        self::assertNull($good->getRenditionUrl());
        self::assertSame([], glob($this->uploads . '/' . $kita->getId() . '/gut-tv*'));
        self::assertNotNull($this->em->getRepository(ArticleImage::class)->findOneBy(['imageUrl' => '/uploads/' . $kita->getId() . '/danach.jpg'])->getRenditionUrl());
    }

    public function testAnImageThatCannotBeReadLeavesNoTemporaryFileBehind(): void
    {
        $kita = $this->makeUser('kita-a');
        $this->publishLayoutArticle($kita, 'Kaputt', '/uploads/' . $kita->getId() . '/fehlt.jpg');
        $before = glob(sys_get_temp_dir() . '/km_rendition_*');

        $this->commandTester()->execute([]);

        self::assertSame($before, glob(sys_get_temp_dir() . '/km_rendition_*'));
    }

    private function commandTester(): CommandTester
    {
        return new CommandTester((new Application(self::$kernel))->find('app:make-article-renditions'));
    }
}
