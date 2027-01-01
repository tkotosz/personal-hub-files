<?php

declare(strict_types=1);

namespace App\Http;

use App\Storage\ReadCache;
use App\Storage\Storage;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;

/**
 * Brings a file into the read cache after a range of it was answered from the storage. The caller
 * has the whole answer by then (Symfony's runner calls fastcgi_finish_request first), but the
 * thread of the server stays busy until the file is there. The last listener: what measures the
 * request does not count this time.
 */
#[AsEventListener(event: 'kernel.terminate', priority: -2048)]
final class FetchAfterAnswer
{
    public function __construct(private readonly Storage $storage, private readonly LoggerInterface $logger)
    {
    }

    public function __invoke(): void
    {
        if (!$this->storage instanceof ReadCache) {
            return;
        }
        try {
            $this->storage->fetchWanted();
        } catch (\Throwable $error) {
            // The next range asks for it again.
            $this->logger->warning('A file could not be brought into the read cache.', ['exception' => $error]);
        }
    }
}
