<?php

declare(strict_types=1);

namespace App\Http;

use App\Storage\Storage;
use Artprima\PrometheusMetricsBundle\Metrics\Renderer;
use Doctrine\DBAL\Connection;
use Prometheus\CollectorRegistry;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Contract endpoints for operations: health and Prometheus metrics. A Google Drive that is not
 * connected yet is reported, not counted as down: the owner connects it from the admin app.
 */
#[AsController]
final class OperationsController
{
    public function __construct(
        private readonly Connection $db,
        private readonly Storage $storage,
        private readonly CollectorRegistry $metrics,
        private readonly Renderer $renderer,
        private readonly string $messageBrokerHost,
    ) {
    }

    #[Route('/health', methods: ['GET'])]
    public function health(): JsonResponse
    {
        $checks = [
            'database' => $this->check(fn () => $this->db->fetchOne('SELECT 1')),
            'message-broker' => $this->check(function (): void {
                $socket = @fsockopen($this->messageBrokerHost, 5672, $errno, $error, 1.0);
                if ($socket === false) {
                    throw new \RuntimeException($error);
                }
                fclose($socket);
            }),
        ];
        $ok = !in_array('down', $checks, true);
        try {
            $checks['storage'] = $this->storage->status();
        } catch (\Throwable) {
            $checks['storage'] = 'down';
        }

        return new JsonResponse(['status' => $ok ? 'ok' : 'down', 'checks' => $checks], $ok ? 200 : 503);
    }

    /** Request metrics come from the bundle; the gauges are read from the database at scrape time. */
    #[Route('/metrics', methods: ['GET'])]
    public function metrics(): Response
    {
        $files = $this->metrics->getOrRegisterGauge('files', 'files', 'Files not deleted, by folder.', ['folder']);
        $bytes = $this->metrics->getOrRegisterGauge('files', 'bytes', 'Bytes of the files not deleted, by folder.', ['folder']);
        foreach ($this->db->fetchAllAssociative('SELECT folder, count(*) AS n, coalesce(sum(size), 0) AS bytes FROM files WHERE deleted_at IS NULL GROUP BY folder') as $row) {
            $files->set((int) $row['n'], [(string) $row['folder']]);
            $bytes->set((int) $row['bytes'], [(string) $row['folder']]);
        }
        $this->metrics->getOrRegisterGauge('files', 'deleted_files', 'Soft-deleted files waiting to be purged.')
            ->set((int) $this->db->fetchOne('SELECT count(*) FROM files WHERE deleted_at IS NOT NULL'));
        $this->metrics->getOrRegisterGauge('files', 'storage_ready', '1 when the storage can be used (Google Drive connected).')
            ->set($this->storage->status() === 'ok' ? 1 : 0);
        $this->metrics->getOrRegisterGauge('files', 'outbox_pending', 'Events not yet sent to the message broker.')
            ->set((int) $this->db->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'outbox' AND delivered_at IS NULL"));
        $this->metrics->getOrRegisterGauge('files', 'failed_messages', 'Messages that failed and wait for a retry by hand.')
            ->set((int) $this->db->fetchOne("SELECT count(*) FROM messenger_messages WHERE queue_name = 'failed'"));

        return $this->renderer->renderResponse();
    }

    private function check(callable $probe): string
    {
        try {
            $probe();

            return 'ok';
        } catch (\Throwable) {
            return 'down';
        }
    }
}
