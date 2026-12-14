<?php

declare(strict_types=1);

namespace App\Http;

use App\Access\Caller;
use App\Files\FileRecords;
use App\Files\Files;
use App\Files\FilesError;
use App\Uploads\UploadGrants;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * One-use uploads into `inbox/` (contract/files.md in personal-hub, "Uploads"), on the public API
 * address. The token in the URL is the only credential: it is checked, and used up, before a byte
 * of the body is read. The file is the owner's and never replaces another.
 */
#[AsController]
final class UploadsController
{
    public function __construct(
        private readonly UploadGrants $grants,
        private readonly Files $files,
        private readonly Spool $spool,
        private readonly LoggerInterface $logger,
        private readonly int $uploadMaxSize,
    ) {
    }

    #[Route('/uploads/{token}', methods: ['PUT'])]
    public function put(Request $request, string $token): Response
    {
        try {
            $grant = $this->grants->claim($token) ?? throw FilesError::uploadRefused();
            [$spooled, $sha256, $size] = $this->spool->body($request, $this->uploadMaxSize);
            try {
                $mediaType = self::mediaType($request, $grant['mediaType']);
                $result = $this->files->put(Caller::owner(), $grant['path'], $spooled, $sha256, $size, $mediaType, true);
            } catch (FilesError $error) {
                // Taken since the URL was made: the same answer as any other taken path.
                throw $error->errorCode === 'precondition_failed' ? FilesError::conflict(sprintf('"%s" exists now: ask for a new upload URL.', $grant['path']->value)) : $error;
            } finally {
                @unlink($spooled);
            }
            $this->grants->fulfilled($grant['id'], (string) $result['file']['id']);
            $this->logger->info('A file was uploaded into the inbox.', ['grant' => $grant['id'], 'path' => $grant['path']->value, 'size' => $size]);

            return new JsonResponse(FileRecords::json($result['file']), 201);
        } catch (FilesError $error) {
            return new JsonResponse(['error' => $error->errorCode, 'message' => $error->getMessage()], $error->status());
        }
    }

    /**
     * The request's Content-Type, unless it says nothing about the file (none, or the generic
     * application/octet-stream that HTTP clients send for raw bytes): then the URL's media type.
     */
    private static function mediaType(Request $request, ?string $fromGrant): string
    {
        $sent = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type', ''))[0]));
        if ($sent !== '' && $sent !== 'application/octet-stream') {
            return $sent;
        }

        return $fromGrant ?? 'application/octet-stream';
    }
}
