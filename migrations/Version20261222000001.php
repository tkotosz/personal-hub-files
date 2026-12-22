<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Files Google Drive knows only an MD5 checksum of (a Google Takeout): no sha256, an md5';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE files ALTER COLUMN sha256 DROP NOT NULL, ADD COLUMN md5 char(32) NULL');
        $this->addSql('ALTER TABLE files ADD CONSTRAINT files_checksum CHECK (sha256 IS NOT NULL OR md5 IS NOT NULL)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE files DROP CONSTRAINT files_checksum, DROP COLUMN md5, ALTER COLUMN sha256 SET NOT NULL');
    }
}
