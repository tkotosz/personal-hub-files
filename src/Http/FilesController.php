<?php

declare(strict_types=1);

namespace App\Http;

use App\Access\Caller;
use App\Access\CallerTokens;
use App\Files\FileRecords;
use App\Files\Files;
use App\Files\FilesError;
use App\Files\Path;
use App\Storage\ByteRange;
use App\Storage\Storage;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Attribute\AsController;
use Symfony\Component\Routing\Attribute\Route;

/**
 * The bytes (contract/files.md in personal-hub, "HTTP API"): on the platform network for
 * services, and on the admin address for the owner through the file route (login-check puts the
 * owner's token on those requests). Every request names its caller with an identity token.
 */
#[AsController]
final class FilesController
{
    private const CHUNK = 1 << 20;

    public function __construct(
        private readonly CallerTokens $tokens,
        private readonly Files $files,
        private readonly FileRecords $records,
        private readonly Storage $storage,
        private readonly LoggerInterface $logger,
        private readonly string $spoolDirectory,
        private readonly int $maxFileSize,
    ) {
    }

    #[Route('/files/{path}', requirements: ['path' => '.+'], methods: ['PUT'])]
    public function put(Request $request, string $path): Response
    {
        return $this->handle($request, function (Caller $caller) use ($request, $path): Response {
            $target = Path::parseFile($path) ?? throw FilesError::invalidPath($path);
            $this->files->mayWrite($caller, $target);
            [$spooled, $sha256, $size] = $this->spool($request);
            try {
                $mediaType = trim(explode(';', (string) $request->headers->get('Content-Type', ''))[0]) ?: 'application/octet-stream';
                $result = $this->files->put($caller, $target, $spooled, $sha256, $size, $mediaType, $request->headers->get('If-None-Match') === '*');
            } finally {
                @unlink($spooled);
            }

            return new JsonResponse(FileRecords::json($result['file']), $result['created'] ? 201 : 200);
        });
    }

    #[Route('/files/{path}', requirements: ['path' => '.+'], methods: ['GET', 'HEAD'])]
    public function read(Request $request, string $path): Response
    {
        return $this->handle($request, function (Caller $caller) use ($request, $path): Response {
            $file = Path::parseFile($path) ?? throw FilesError::invalidPath($path);
            $this->files->mayRead($caller, $file);

            return $this->content($request, $this->records->findByPath($file) ?? throw FilesError::notFound(sprintf('File "%s"', $path)));
        });
    }

    #[Route('/files/{path}', requirements: ['path' => '.+'], methods: ['DELETE'])]
    public function delete(Request $request, string $path): Response
    {
        return $this->handle($request, function (Caller $caller) use ($path): Response {
            $this->files->deleteByPath($caller, Path::parseFile($path) ?? throw FilesError::invalidPath($path));

            return new Response(null, 204);
        });
    }

    #[Route('/ids/{id}', methods: ['GET', 'HEAD'])]
    public function readById(Request $request, string $id): Response
    {
        return $this->handle($request, function (Caller $caller) use ($request, $id): Response {
            $file = $this->records->findById($id);
            if ($file === null || $file['deletedAt'] !== null) {
                throw FilesError::notFound('File');
            }
            $this->files->mayRead($caller, Path::parseFile((string) $file['path']) ?? throw FilesError::notFound('File'));

            return $this->content($request, $file);
        });
    }

    #[Route('/list/{path}', requirements: ['path' => '.+'], methods: ['GET'])]
    public function list(Request $request, string $path): Response
    {
        return $this->handle($request, function (Caller $caller) use ($request, $path): Response {
            $directory = Path::parse($path) ?? throw FilesError::invalidPath($path);
            $this->files->mayRead($caller, $directory);
            if (!$this->records->directoryExists($directory)) {
                throw FilesError::notFound(sprintf('Directory "%s"', $path));
            }
            $limit = max(1, min(1000, (int) $request->query->get('limit', '1000')));
            $page = $this->records->list($directory, filter_var($request->query->get('deep', 'false'), FILTER_VALIDATE_BOOL), $request->query->get('after'), $limit);
            $items = array_map(static fn (array $entry): array => $entry['type'] === 'file' ? ['type' => 'file', ...FileRecords::json($entry)] : $entry, $page['items']);

            return new JsonResponse(['items' => $items, 'next' => $page['next']]);
        });
    }

    #[Route('/move', methods: ['POST'])]
    public function move(Request $request): Response
    {
        return $this->handle($request, function (Caller $caller) use ($request): Response {
            [$from, $to, $overwrite] = self::fromAndTo($request);

            return new JsonResponse(FileRecords::json($this->files->move($caller, $from, $to, $overwrite)));
        });
    }

    #[Route('/copy', methods: ['POST'])]
    public function copy(Request $request): Response
    {
        return $this->handle($request, function (Caller $caller) use ($request): Response {
            [$from, $to, $overwrite] = self::fromAndTo($request);

            return new JsonResponse(FileRecords::json($this->files->copy($caller, $from, $to, $overwrite)));
        });
    }

    #[Route('/directories/{path}', requirements: ['path' => '.+'], methods: ['PUT'])]
    public function createDirectory(Request $request, string $path): Response
    {
        return $this->handle($request, function (Caller $caller) use ($path): Response {
            $created = $this->files->createDirectory($caller, Path::parse($path) ?? throw FilesError::invalidPath($path));

            return new Response(null, $created ? 201 : 200);
        });
    }

    #[Route('/directories/{path}', requirements: ['path' => '.+'], methods: ['GET', 'HEAD'])]
    public function directoryExists(Request $request, string $path): Response
    {
        return $this->handle($request, function (Caller $caller) use ($path): Response {
            $directory = Path::parse($path) ?? throw FilesError::invalidPath($path);
            $this->files->mayRead($caller, $directory);

            return new Response(null, $this->records->directoryExists($directory) ? 200 : 404);
        });
    }

    #[Route('/directories/{path}', requirements: ['path' => '.+'], methods: ['DELETE'])]
    public function deleteDirectory(Request $request, string $path): Response
    {
        return $this->handle($request, function (Caller $caller) use ($path): Response {
            $this->files->deleteDirectory($caller, Path::parse($path) ?? throw FilesError::invalidPath($path));

            return new Response(null, 204);
        });
    }

    /** @param callable(Caller): Response $action */
    private function handle(Request $request, callable $action): Response
    {
        try {
            $caller = $this->tokens->callerOf($request->headers->get('Authorization')) ?? throw FilesError::unauthenticated();

            return $action($caller);
        } catch (FilesError $error) {
            $response = new JsonResponse(['error' => $error->errorCode, 'message' => $error->getMessage()], $error->status());
            if ($error->errorCode === 'unauthenticated') {
                $response->headers->set('WWW-Authenticate', 'Bearer');
            }

            return $response;
        }
    }

    /** @param array<string, mixed> $file */
    private function content(Request $request, array $file): Response
    {
        $size = (int) $file['size'];
        $range = ByteRange::fromHeader($request->headers->get('Range'), $size);
        $headers = [
            'Content-Type' => (string) $file['mediaType'],
            'Last-Modified' => gmdate('D, d M Y H:i:s', (int) strtotime((string) $file['updatedAt'])) . ' GMT',
            'ETag' => '"' . $file['sha256'] . '"',
            'X-File-Id' => (string) $file['id'],
            // The path, each segment percent-encoded (UTF-8), so a header can carry any name.
            'X-File-Path' => implode('/', array_map('rawurlencode', explode('/', (string) $file['path']))),
            'Accept-Ranges' => 'bytes',
        ];
        if ($range === false) {
            return new JsonResponse(['error' => 'range', 'message' => 'The requested range is outside the file.'], 416, ['Content-Range' => 'bytes */' . $size]);
        }
        $status = 200;
        $length = $size;
        if ($range !== null) {
            $status = 206;
            $length = $range->length();
            $headers['Content-Range'] = sprintf('bytes %d-%d/%d', $range->start, $range->end, $size);
        }
        $headers['Content-Length'] = (string) $length;
        if ($request->isMethod('HEAD')) {
            return new Response(null, $status, $headers);
        }
        $stream = $this->storage->open((string) $file['storageRef'], (string) $file['sha256'], $range);

        return new StreamedResponse(function () use ($stream, $length): void {
            $left = $length;
            while ($left > 0 && !feof($stream)) {
                $chunk = fread($stream, min(self::CHUNK, $left));
                if ($chunk === false || $chunk === '') {
                    break;
                }
                echo $chunk;
                flush();
                $left -= strlen($chunk);
            }
            fclose($stream);
            if ($left > 0) {
                $this->logger->error('A file ended early while it was sent.', ['missingBytes' => $left]);
            }
        }, $status, $headers);
    }

    /**
     * Copies the request body to a local file, hashing it on the way, within the size limit.
     *
     * @return array{0: string, 1: string, 2: int} the local file, its sha256 and size
     */
    private function spool(Request $request): array
    {
        $declared = $request->headers->get('Content-Length');
        if ($declared !== null && (int) $declared > $this->maxFileSize) {
            throw FilesError::tooLarge($this->maxFileSize);
        }
        if (!is_dir($this->spoolDirectory)) {
            @mkdir($this->spoolDirectory, 0o770, true);
        }
        $local = tempnam($this->spoolDirectory, 'upload-');
        $target = $local === false ? false : fopen($local, 'wb');
        if ($local === false || $target === false) {
            throw new \RuntimeException(sprintf('Could not write to %s.', $this->spoolDirectory));
        }
        $source = $request->getContent(true);
        $hash = hash_init('sha256');
        $size = 0;
        try {
            while (!feof($source)) {
                $chunk = fread($source, self::CHUNK);
                if ($chunk === false || $chunk === '') {
                    continue;
                }
                $size += strlen($chunk);
                if ($size > $this->maxFileSize) {
                    throw FilesError::tooLarge($this->maxFileSize);
                }
                hash_update($hash, $chunk);
                fwrite($target, $chunk);
            }
        } catch (\Throwable $e) {
            fclose($target);
            @unlink($local);
            throw $e;
        }
        fclose($target);

        return [$local, hash_final($hash), $size];
    }

    /** @return array{0: Path, 1: Path, 2: bool} from, to, and whether an existing target is replaced */
    private static function fromAndTo(Request $request): array
    {
        $body = json_decode($request->getContent(), true);
        $from = is_array($body) && is_string($body['from'] ?? null) ? $body['from'] : '';
        $to = is_array($body) && is_string($body['to'] ?? null) ? $body['to'] : '';
        $overwrite = is_array($body) && ($body['overwrite'] ?? false) === true;

        return [Path::parseFile($from) ?? throw FilesError::invalidPath($from), Path::parseFile($to) ?? throw FilesError::invalidPath($to), $overwrite];
    }
}
