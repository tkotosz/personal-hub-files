<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261212000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Files, directories, the Google Drive connection and folders, and the Messenger tables (outbox and failed messages)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE files (
                id uuid PRIMARY KEY,
                path text NOT NULL,
                folder text NOT NULL,
                size bigint NOT NULL,
                media_type text NOT NULL,
                sha256 char(64) NOT NULL,
                storage_ref text NOT NULL,
                created_at timestamptz NOT NULL,
                updated_at timestamptz NOT NULL,
                deleted_at timestamptz NULL
            )
            SQL);
        // One file per path among those not deleted; deleted ones keep their path for a restore.
        $this->addSql('CREATE UNIQUE INDEX files_path ON files (path) WHERE deleted_at IS NULL');
        $this->addSql('CREATE INDEX files_folder ON files (folder, id) WHERE deleted_at IS NULL');
        $this->addSql('CREATE INDEX files_path_prefix ON files (path text_pattern_ops)');
        // Directories created on purpose (others exist because files are in them).
        $this->addSql('CREATE TABLE directories (path text PRIMARY KEY, created_at timestamptz NOT NULL)');
        $this->addSql(<<<'SQL'
            CREATE TABLE drive_connection (
                id smallint PRIMARY KEY CHECK (id = 1),
                refresh_token text NOT NULL,
                account text NULL,
                connected_at timestamptz NOT NULL,
                last_error text NULL
            )
            SQL);
        // Path => Drive folder id ('' is the root folder).
        $this->addSql('CREATE TABLE drive_folders (path text PRIMARY KEY, drive_id text NOT NULL)');
        $this->addSql(<<<'SQL'
            CREATE TABLE messenger_messages (
                id bigserial PRIMARY KEY,
                body text NOT NULL,
                headers text NOT NULL,
                queue_name varchar(190) NOT NULL,
                created_at timestamp(0) NOT NULL,
                available_at timestamp(0) NOT NULL,
                delivered_at timestamp(0) NULL
            )
            SQL);
        $this->addSql('CREATE INDEX messenger_messages_queue ON messenger_messages (queue_name, available_at, delivered_at, id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE messenger_messages');
        $this->addSql('DROP TABLE drive_folders');
        $this->addSql('DROP TABLE drive_connection');
        $this->addSql('DROP TABLE directories');
        $this->addSql('DROP TABLE files');
    }
}
