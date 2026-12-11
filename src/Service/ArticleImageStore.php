<?php

namespace App\Service;

use App\Entity\ArticleImage;
use App\Entity\User;
use App\Repository\ArticleImageRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Takes the images of articles that arrange their slide themselves. An image
 * is stored the moment it is chosen and waits for its article to be saved.
 */
final readonly class ArticleImageStore
{
    private const KEPT_WITHOUT_AN_ARTICLE = '-24 hours';

    public function __construct(
        private TvImagePreparer $tvImagePreparer,
        private ImageUploader $imageUploader,
        private ArticleImageRepository $articleImageRepository,
        private EntityManagerInterface $entityManager,
    ) {
    }

    /**
     * @throws DocumentConversionException|ImageDownscaleException with a user-facing German message
     */
    public function store(UploadedFile $file, User $owner): ArticleImage
    {
        $this->tvImagePreparer->prepareForLayout($file->getPathname());
        [$width, $height] = getimagesize($file->getPathname());

        $this->removeAbandonedImagesOf($owner);
        $image = new ArticleImage($owner, $this->imageUploader->upload($file, $owner->getId()), $width, $height);
        $this->entityManager->persist($image);
        $this->entityManager->flush();

        return $image;
    }

    /**
     * The image of an article shown beside its text, as an image a layout can
     * place. It is a copy: the article keeps its own until it is saved.
     *
     * @throws DocumentConversionException|ImageDownscaleException with a user-facing German message
     * @throws \RuntimeException when the article's image file is missing
     */
    public function storeCopyOf(string $imageUrl, User $owner): ArticleImage
    {
        $original = $this->imageUploader->pathOf($imageUrl);
        if (!is_file($original)) {
            throw new \RuntimeException(sprintf('The image "%s" of the article is not on the disk.', $imageUrl));
        }

        $copy = tempnam(sys_get_temp_dir(), 'km_article_image_');
        copy($original, $copy);

        // The last argument lets a file that no browser sent be moved into the uploads.
        return $this->store(new UploadedFile($copy, basename($imageUrl), null, null, true), $owner);
    }

    private function removeAbandonedImagesOf(User $owner): void
    {
        $uploadedBefore = new \DateTimeImmutable(self::KEPT_WITHOUT_AN_ARTICLE);
        foreach ($this->articleImageRepository->findAbandoned($owner, $uploadedBefore) as $image) {
            $owner->getArticleImages()->removeElement($image);
            $this->entityManager->remove($image);
        }
    }
}
