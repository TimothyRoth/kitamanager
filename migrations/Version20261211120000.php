<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261211120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add content.Layout and article_image: an article can arrange title, text and several images on its slide.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content ADD COLUMN Layout CLOB DEFAULT NULL');
        $this->addSql('CREATE TABLE article_image (id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL, image_url VARCHAR(255) NOT NULL, width INTEGER NOT NULL, height INTEGER NOT NULL, created_at DATETIME NOT NULL, content_id INTEGER DEFAULT NULL, owner_id INTEGER NOT NULL, CONSTRAINT FK_B28A764E84A0A3ED FOREIGN KEY (content_id) REFERENCES content (id) NOT DEFERRABLE INITIALLY IMMEDIATE, CONSTRAINT FK_B28A764E7E3C61F9 FOREIGN KEY (owner_id) REFERENCES "user" (id) NOT DEFERRABLE INITIALLY IMMEDIATE)');
        $this->addSql('CREATE INDEX IDX_B28A764E84A0A3ED ON article_image (content_id)');
        $this->addSql('CREATE INDEX IDX_B28A764E7E3C61F9 ON article_image (owner_id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE article_image');
        $this->addSql('ALTER TABLE content DROP COLUMN Layout');
    }
}
