<?php

declare(strict_types=1);

namespace App\Storage\GoogleDrive;

use Doctrine\DBAL\Connection;

/**
 * The owner's Google Drive connection: the refresh token (encrypted with FILES_ENCRYPTION_KEY),
 * the account, the last error. One row; connected from the admin app (connectGoogleDrive).
 */
final class DriveConnection
{
    private readonly string $key;

    public function __construct(private readonly Connection $db, string $encryptionKey)
    {
        $key = base64_decode($encryptionKey, true);
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES) {
            throw new \InvalidArgumentException('FILES_ENCRYPTION_KEY must be 32 bytes, base64 encoded.');
        }
        $this->key = $key;
    }

    public function save(string $refreshToken, ?string $account): void
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $sealed = base64_encode($nonce . sodium_crypto_secretbox($refreshToken, $nonce, $this->key));
        $this->db->executeStatement(<<<'SQL'
            INSERT INTO drive_connection (id, refresh_token, account, connected_at, last_error)
            VALUES (1, ?, ?, now(), NULL)
            ON CONFLICT (id) DO UPDATE SET refresh_token = excluded.refresh_token, account = excluded.account,
                connected_at = excluded.connected_at, last_error = NULL
            SQL, [$sealed, $account]);
    }

    public function refreshToken(): ?string
    {
        $sealed = $this->db->fetchOne('SELECT refresh_token FROM drive_connection WHERE id = 1');
        if (!is_string($sealed)) {
            return null;
        }
        $raw = base64_decode($sealed, true);
        if ($raw === false || strlen($raw) <= SODIUM_CRYPTO_SECRETBOX_NONCEBYTES) {
            return null;
        }
        $token = sodium_crypto_secretbox_open(substr($raw, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), substr($raw, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES), $this->key);

        return $token === false ? null : $token;
    }

    public function recordError(?string $error): void
    {
        $this->db->executeStatement('UPDATE drive_connection SET last_error = ? WHERE id = 1', [$error === null ? null : mb_substr($error, 0, 500)]);
    }

    /** The owner picked the hub's root folder in Google's file picker: the hub may see all of it. */
    public function grantRoot(): void
    {
        $this->db->executeStatement('UPDATE drive_connection SET root_granted_at = now() WHERE id = 1');
    }

    /** @return array{connected: bool, account: ?string, connectedAt: ?string, lastError: ?string, rootGranted: bool} */
    public function status(): array
    {
        $row = $this->db->fetchAssociative('SELECT account, connected_at, last_error, root_granted_at FROM drive_connection WHERE id = 1');
        if ($row === false) {
            return ['connected' => false, 'account' => null, 'connectedAt' => null, 'lastError' => null, 'rootGranted' => false];
        }

        return [
            'connected' => true,
            'account' => is_string($row['account']) ? $row['account'] : null,
            'connectedAt' => (new \DateTimeImmutable((string) $row['connected_at']))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.v\Z'),
            'lastError' => is_string($row['last_error']) ? $row['last_error'] : null,
            'rootGranted' => $row['root_granted_at'] !== null,
        ];
    }

    public function forget(): void
    {
        $this->db->executeStatement('DELETE FROM drive_connection');
        $this->db->executeStatement('DELETE FROM drive_folders');
    }
}
