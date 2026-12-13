<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261213000002 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Full Drive access: the objects the service may touch, files that left the hub\'s Drive folder by hand, the last scan; the picker grant goes';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE drive_connection DROP COLUMN root_granted_at');
        $this->addSql('ALTER TABLE drive_connection ADD COLUMN last_scan_at timestamptz NULL');
        $this->addSql('ALTER TABLE drive_connection ADD COLUMN last_scan jsonb NULL');
        // Every Drive object the service created or found under its root folder: the only ones it touches.
        $this->addSql('CREATE TABLE drive_objects (drive_id text PRIMARY KEY, created_at timestamptz NOT NULL)');
        $this->addSql('INSERT INTO drive_objects (drive_id, created_at) SELECT storage_ref, now() FROM files ON CONFLICT DO NOTHING');
        // Moved out of the hub's Drive folder or deleted for good in Drive by hand: deleted here, not restorable.
        $this->addSql('ALTER TABLE files ADD COLUMN left_storage_at timestamptz NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE files DROP COLUMN left_storage_at');
        $this->addSql('DROP TABLE drive_objects');
        $this->addSql('ALTER TABLE drive_connection DROP COLUMN last_scan');
        $this->addSql('ALTER TABLE drive_connection DROP COLUMN last_scan_at');
        $this->addSql('ALTER TABLE drive_connection ADD COLUMN root_granted_at timestamptz NULL');
    }
}
