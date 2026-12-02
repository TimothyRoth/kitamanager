<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261203120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add content.Title_Centered: the title of an article is left-aligned or centred.';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content ADD COLUMN Title_Centered BOOLEAN DEFAULT 0 NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE content DROP COLUMN Title_Centered');
    }
}
