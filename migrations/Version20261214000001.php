<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261214000001 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Upload grants: one-use upload URLs into inbox/ (only the token\'s sha256 is kept)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE upload_grants (
                id uuid PRIMARY KEY,
                token_hash text NOT NULL UNIQUE,
                path text NOT NULL,
                media_type text NULL,
                created_at timestamptz NOT NULL,
                expires_at timestamptz NOT NULL,
                used_at timestamptz NULL,
                file_id uuid NULL
            )
            SQL);
        $this->addSql('CREATE INDEX upload_grants_expires_at ON upload_grants (expires_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE upload_grants');
    }
}
