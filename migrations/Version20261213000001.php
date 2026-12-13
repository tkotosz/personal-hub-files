<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Google Drive: when the owner granted the hub\'s whole root folder (picked in Google\'s file picker)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE drive_connection ADD COLUMN root_granted_at timestamptz NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE drive_connection DROP COLUMN root_granted_at');
    }
}
