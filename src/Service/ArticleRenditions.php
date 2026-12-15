<?php

namespace App\Service;

use App\Entity\ArticleImage;
use App\Entity\Content;
use App\Layout\Rendition;
use App\Repository\ArticleImageRepository;
use Symfony\Component\HttpFoundation\File\UploadedFile;

/**
 * Gives the images of an article that arranges its slide the renditions the
 * TV shows, each made from the stored file for the box the image stands in.
 */
final readonly class ArticleRenditions
{
    /**
     * A TV polls every 30 seconds; until then it may still ask for the
     * rendition a save replaced.
     */
    private const RETIRED_RENDITIONS_KEPT = '-5 minutes';

    public function __construct(
        private ImageDownscaler $imageDownscaler,
        private ImageUploader $imageUploader,
        private ArticleImageRepository $articleImageRepository,
    ) {
    }

    /**
     * An image that has the rendition its box needs keeps it. Nothing is
     * stored when one rendition cannot be made.
     *
     * @throws ImageDownscaleException with a user-facing German message
     */
    public function makeFor(Content $article): void
    {
        $this->removeRetiredRenditions();

        // Images take their renditions only once all are made: a later flush
        // would otherwise store addresses of files removed here.
        $made = [];
        try {
            foreach ($article->getLayout()->images as $box) {
                $image = $article->imageWithId($box->imageId);
                $rendition = $box->renditionOf($image->getWidth(), $image->getHeight());
                if (!$image->hasRendition($rendition)) {
                    $made[] = [$image, $rendition, $this->store($image, $rendition)];
                }
            }
        } catch (ImageDownscaleException $e) {
            foreach ($made as [, , $url]) {
                $this->imageUploader->delete($url);
            }

            throw $e;
        }

        foreach ($made as [$image, $rendition, $url]) {
            $this->imageUploader->delete($image->useRendition($url, $rendition));
        }
    }

    /**
     * @return string the address of the stored rendition
     *
     * @throws ImageDownscaleException with a user-facing German message
     */
    private function store(ArticleImage $image, Rendition $rendition): string
    {
        $file = tempnam(sys_get_temp_dir(), 'km_rendition_');
        try {
            $this->imageDownscaler->writeRendition($this->imageUploader->pathOf($image->getImageUrl()), $file, $rendition);
            $name = pathinfo($image->getImageUrl(), PATHINFO_FILENAME) . '-tv';

            // The last argument lets a file that no browser sent be moved into the uploads.
            return $this->imageUploader->upload(new UploadedFile($file, $name, null, null, true), $image->getOwner()->getId());
        } finally {
            if (is_file($file)) {
                unlink($file);
            }
        }
    }

    private function removeRetiredRenditions(): void
    {
        foreach ($this->articleImageRepository->findWithRenditionRetiredBefore(new \DateTimeImmutable(self::RETIRED_RENDITIONS_KEPT)) as $image) {
            $this->imageUploader->delete($image->getRetiredRenditionUrl());
            $image->forgetRetiredRendition();
        }
    }
}
