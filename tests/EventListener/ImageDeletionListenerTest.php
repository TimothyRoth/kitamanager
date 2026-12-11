<?php

namespace App\Tests\EventListener;

use App\Entity\ArticleImage;
use App\Entity\Content;
use App\Entity\User;
use App\Enum\ContentType;
use App\Service\ImageUploader;
use App\Tests\AppKernelTestCase;

/**
 * Ensures Doctrine preRemove hooks delete uploaded files from disk.
 * Uses the test uploads dir (var/uploads_test), never public/uploads.
 */
final class ImageDeletionListenerTest extends AppKernelTestCase
{
    private ImageUploader $uploader;
    private string $uploadsDir;
    private User $user;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $this->uploader = $container->get(ImageUploader::class);
        $this->uploadsDir = $this->uploader->getTargetDirectory();

        if (!is_dir($this->uploadsDir)) {
            mkdir($this->uploadsDir, 0777, true);
        }
        $this->openFreshDatabase();
        $this->user = $this->makeUser('listener-user');
    }

    protected function tearDown(): void
    {
        $userDir = $this->uploadsDir . '/' . $this->user->getId();
        if (is_dir($userDir)) {
            foreach (glob($userDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($userDir);
        }

        parent::tearDown();
    }

    public function testRemovingContentDeletesImageFile(): void
    {
        $userDir = $this->uploadsDir . '/' . $this->user->getId();
        mkdir($userDir, 0777, true);
        $absolute = $userDir . '/to-delete.jpg';
        file_put_contents($absolute, 'jpeg-bytes');
        $url = '/uploads/' . $this->user->getId() . '/to-delete.jpg';

        $content = new Content();
        $content->setType(ContentType::IMAGE);
        $content->setImageUrl($url);
        $content->setCreator($this->user);
        $this->em->persist($content);
        $this->em->flush();

        $this->em->remove($content);
        $this->em->flush();

        self::assertFileDoesNotExist($absolute);
    }

    public function testRemovingUserDeletesUploadDirectory(): void
    {
        $userDir = $this->uploadsDir . '/' . $this->user->getId();
        mkdir($userDir, 0777, true);
        file_put_contents($userDir . '/keep-me-not.jpg', 'x');

        $this->em->remove($this->user);
        $this->em->flush();

        self::assertDirectoryDoesNotExist($userDir);
    }

    public function testRemovingAnArticleDeletesTheFilesOfItsImages(): void
    {
        $absolute = $this->storeFile('ausflug.jpg');
        $article = $this->makeArticle($this->user, 'Ausflug');
        $article->addImage(new ArticleImage($this->user, $this->urlOf('ausflug.jpg'), 1600, 1200));
        $this->em->flush();

        $this->em->remove($article);
        $this->em->flush();

        self::assertFileDoesNotExist($absolute);
        self::assertSame(0, $this->em->getRepository(ArticleImage::class)->count([]));
    }

    public function testRemovingAnImageOfAnArticleDeletesItsFile(): void
    {
        $absolute = $this->storeFile('ausflug.jpg');
        $image = new ArticleImage($this->user, $this->urlOf('ausflug.jpg'), 1600, 1200);
        $this->em->persist($image);
        $this->em->flush();

        $this->em->remove($image);
        $this->em->flush();

        self::assertFileDoesNotExist($absolute);
    }

    public function testRemovingAUserRemovesTheImagesOfArticlesNeverSaved(): void
    {
        $this->storeFile('nie-gespeichert.jpg');
        $this->em->persist(new ArticleImage($this->user, $this->urlOf('nie-gespeichert.jpg'), 1600, 1200));
        $this->em->flush();
        $this->em->clear();

        $this->em->remove($this->em->find(User::class, $this->user->getId()));
        $this->em->flush();

        self::assertSame(0, $this->em->getRepository(ArticleImage::class)->count([]));
        self::assertDirectoryDoesNotExist($this->uploadsDir . '/' . $this->user->getId());
    }

    private function storeFile(string $name): string
    {
        $userDir = $this->uploadsDir . '/' . $this->user->getId();
        if (!is_dir($userDir)) {
            mkdir($userDir, 0777, true);
        }
        file_put_contents($userDir . '/' . $name, 'jpeg-bytes');

        return $userDir . '/' . $name;
    }

    private function urlOf(string $name): string
    {
        return '/uploads/' . $this->user->getId() . '/' . $name;
    }
}
