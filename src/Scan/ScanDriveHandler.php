<?php

declare(strict_types=1);

namespace App\Scan;

use App\Files\Files;
use App\Storage\GoogleDrive\DriveClient;
use App\Storage\GoogleDrive\DriveConnection;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Runs the scan when the files are in a connected Google Drive; a failed scan is logged and kept
 * as the connection's last error (the admin app shows it), and the next hour tries again.
 */
#[AsMessageHandler]
final class ScanDriveHandler
{
    public function __construct(
        private readonly Files $files,
        private readonly DriveClient $drive,
        private readonly DriveConnection $connection,
        private readonly LoggerInterface $logger,
        private readonly string $storageName,
    ) {
    }

    public function __invoke(ScanDrive $message): void
    {
        if ($this->storageName !== 'google-drive' || !$this->drive->isConnected()) {
            return;
        }
        try {
            $result = $this->files->scan();
            $this->logger->info('Drive scan', ['added' => count($result['added'])] + array_diff_key($result, ['added' => true]));
        } catch (\Throwable $e) {
            $this->connection->recordError('The Drive scan failed: ' . $e->getMessage());
            $this->logger->error('Drive scan failed', ['exception' => $e]);
        }
    }
}
