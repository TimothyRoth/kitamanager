<?php

namespace App\Entity;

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
}
