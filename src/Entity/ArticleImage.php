<?php

namespace App\Entity;

use App\Layout\ImageBox;
use App\Layout\Rendition;
use App\Layout\ShownImage;
use App\Repository\ArticleImageRepository;
use Doctrine\ORM\Mapping as ORM;

/**
 * One image of an article that arranges its slide itself. It is stored the
 * moment it is chosen and belongs to no article until that article is saved.
 */
#[ORM\Entity(repositoryClass: ArticleImageRepository::class)]
#[ORM\Table(name: 'article_image')]
class ArticleImage
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(inversedBy: 'images')]
    #[ORM\JoinColumn(name: 'content_id', nullable: true)]
    private ?Content $content = null;

    /**
     * The creator of the article, also when the admin put the image in.
     */
    #[ORM\ManyToOne(inversedBy: 'articleImages')]
    #[ORM\JoinColumn(name: 'owner_id', nullable: false)]
    private User $owner;

    #[ORM\Column(name: 'image_url', length: 255)]
    private string $imageUrl;

    /**
     * Pixels of the stored file.
     */
    #[ORM\Column]
    private int $width;

    #[ORM\Column]
    private int $height;

    #[ORM\Column(name: 'created_at')]
    private \DateTimeImmutable $createdAt;

    /**
     * What the TV shows instead of the stored file, and Rendition::key() of
     * what it was made for. An image without one is shown whole.
     */
    #[ORM\Column(name: 'rendition_url', length: 255, nullable: true)]
    private ?string $renditionUrl = null;

    #[ORM\Column(name: 'rendition_key', length: 64, nullable: true)]
    private ?string $renditionKey = null;

    /**
     * The rendition replaced last. TVs that loaded the slide before the
     * replacement ask for it until their next poll.
     */
    #[ORM\Column(name: 'retired_rendition_url', length: 255, nullable: true)]
    private ?string $retiredRenditionUrl = null;

    #[ORM\Column(name: 'rendition_retired_at', nullable: true)]
    private ?\DateTimeImmutable $renditionRetiredAt = null;

    public function __construct(User $owner, string $imageUrl, int $width, int $height)
    {
        $this->owner = $owner;
        $this->imageUrl = $imageUrl;
        $this->width = $width;
        $this->height = $height;
        $this->createdAt = new \DateTimeImmutable();

        // Nothing but the ORM removes these rows with their owner (SQLite does
        // not enforce the foreign keys here), and it walks this collection.
        $owner->getArticleImages()->add($this);
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getContent(): ?Content
    {
        return $this->content;
    }

    public function setContent(?Content $content): static
    {
        $this->content = $content;

        return $this;
    }

    public function getOwner(): User
    {
        return $this->owner;
    }

    public function getImageUrl(): string
    {
        return $this->imageUrl;
    }

    public function getWidth(): int
    {
        return $this->width;
    }

    public function getHeight(): int
    {
        return $this->height;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getRenditionUrl(): ?string
    {
        return $this->renditionUrl;
    }

    /**
     * The rendition where the image has the one the box needs, else the stored file.
     */
    public function shownOnTvIn(ImageBox $box): ShownImage
    {
        $rendition = $box->renditionOf($this->width, $this->height);

        return $this->hasRendition($rendition) ? new ShownImage($this->renditionUrl, $rendition->frame) : $this->storedFileIn($box);
    }

    public function storedFileIn(ImageBox $box): ShownImage
    {
        return new ShownImage($this->imageUrl, $box->frameOf($this->width, $this->height));
    }

    public function hasRendition(Rendition $rendition): bool
    {
        return null !== $this->renditionUrl && $rendition->key() === $this->renditionKey;
    }

    /**
     * @return string|null the rendition retired before, which nothing asks for any more
     */
    public function useRendition(string $url, Rendition $rendition): ?string
    {
        $unused = null;
        if (null !== $this->renditionUrl) {
            $unused = $this->retiredRenditionUrl;
            $this->retiredRenditionUrl = $this->renditionUrl;
            $this->renditionRetiredAt = new \DateTimeImmutable();
        }

        $this->renditionUrl = $url;
        $this->renditionKey = $rendition->key();

        return $unused;
    }

    public function getRetiredRenditionUrl(): ?string
    {
        return $this->retiredRenditionUrl;
    }

    public function forgetRetiredRendition(): void
    {
        $this->retiredRenditionUrl = null;
        $this->renditionRetiredAt = null;
    }
}
