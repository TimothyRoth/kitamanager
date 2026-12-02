<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261202224015 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add content.Background_Color: an article without an image has a background colour instead.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content ADD COLUMN Background_Color VARCHAR(7) DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content DROP COLUMN Background_Color');
    }
}
