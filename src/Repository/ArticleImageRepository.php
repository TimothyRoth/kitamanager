<?php

namespace App\Repository;

use App\Entity\ArticleImage;
use App\Entity\User;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<ArticleImage>
 */
class ArticleImageRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, ArticleImage::class);
    }

    /**
     * An image its owner has uploaded for an article that is not saved yet.
     */
    public function findPending(int $id, User $owner): ?ArticleImage
    {
        return $this->findOneBy(['id' => $id, 'owner' => $owner, 'content' => null]);
    }

    /**
     * Images whose replaced rendition no TV asks for any more.
     *
     * @return ArticleImage[]
     */
    public function findWithRenditionRetiredBefore(\DateTimeImmutable $retiredBefore): array
    {
        return $this->createQueryBuilder('image')
            ->andWhere('image.renditionRetiredAt < :retiredBefore')
            ->setParameter('retiredBefore', $retiredBefore)
            ->getQuery()
            ->getResult();
    }

    /**
     * Images uploaded for articles that were never saved.
     *
     * @return ArticleImage[]
     */
    public function findAbandoned(User $owner, \DateTimeImmutable $uploadedBefore): array
    {
        return $this->createQueryBuilder('image')
            ->andWhere('image.owner = :owner')
            ->andWhere('image.content IS NULL')
            ->andWhere('image.createdAt < :uploadedBefore')
            ->setParameter('owner', $owner)
            ->setParameter('uploadedBefore', $uploadedBefore)
            ->getQuery()
            ->getResult();
    }
}
