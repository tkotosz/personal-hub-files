<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'The Drive refresh token is kept by the connections service now: the encrypted copy goes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE drive_connection DROP COLUMN refresh_token');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE drive_connection ADD COLUMN refresh_token text NULL');
    }
}
