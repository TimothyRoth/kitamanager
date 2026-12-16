<?php

namespace App\Service;

use App\Entity\ArticleImage;
use App\Entity\Content;
use App\Layout\InvalidLayoutException;
use App\Layout\SlideLayout;
use App\Repository\ArticleImageRepository;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerInterface;

/**
 * Gives an article the layout its form sent, with the images that layout
 * names and its texts cleaned like every article text.
 */
final readonly class ArticleArranger
{
    public function __construct(
        private ArticleImageRepository $articleImageRepository,
        #[Target('article_body')] private HtmlSanitizerInterface $articleBodySanitizer,
    ) {
    }

    /**
     * Images the article had and the layout no longer names leave the article;
     * the ORM removes them, and their files, when the article is saved.
     *
     * @param array<mixed> $submitted the shape SlideLayout::toArray() writes
     *
     * @throws InvalidLayoutException when the layout breaks a rule or names an image that is not the article's to use
     */
    public function arrange(Content $article, array $submitted): void
    {
        $layout = SlideLayout::fromArray($submitted, $article->getContent())->withTextsCleanedBy($this->articleBodySanitizer->sanitize(...));
        $placed = array_map(fn (int $id) => $this->imageFor($article, $id), $layout->imageIds());

        foreach ($article->getImages()->toArray() as $image) {
            if (!in_array($image, $placed, true)) {
                $article->removeImage($image);
            }
        }
        foreach ($placed as $image) {
            $article->addImage($image);
        }

        $article->setLayout($layout);
    }

    private function imageFor(Content $article, int $id): ArticleImage
    {
        $image = $article->imageWithId($id) ?? $this->articleImageRepository->findPending($id, $article->getCreator());
        if (null === $image) {
            throw new InvalidLayoutException(sprintf('Image %d is neither one of the article nor waiting for an article of its creator.', $id));
        }

        return $image;
    }
}
