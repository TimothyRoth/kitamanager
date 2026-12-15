<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215163116 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add the rendition of an article image: the part its box shows, at the size the TV shows it.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE article_image ADD COLUMN rendition_url VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE article_image ADD COLUMN rendition_key VARCHAR(64) DEFAULT NULL');
        $this->addSql('ALTER TABLE article_image ADD COLUMN retired_rendition_url VARCHAR(255) DEFAULT NULL');
        $this->addSql('ALTER TABLE article_image ADD COLUMN rendition_retired_at DATETIME DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE article_image DROP COLUMN rendition_retired_at');
        $this->addSql('ALTER TABLE article_image DROP COLUMN retired_rendition_url');
        $this->addSql('ALTER TABLE article_image DROP COLUMN rendition_key');
        $this->addSql('ALTER TABLE article_image DROP COLUMN rendition_url');
    }
}
