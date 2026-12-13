<?php

declare(strict_types=1);

namespace App\GraphQL;

use App\Access\AccessRules;
use App\Access\Caller;
use App\Files\FileRecords;
use App\Files\Files;
use App\Files\FilesError;
use App\Files\Path;
use App\Storage\GoogleDrive\DriveClient;
use App\Storage\GoogleDrive\DriveConnection;
use GraphQL\Error\UserError as GraphQLUserError;
use PersonalHub\Sdk\GraphQL\Connection as Page;
use Psr\Log\LoggerInterface;
use Tkotosz\GraphQLFederation\Subgraph;

/**
 * The admin subgraph: schema file + resolver map. Built per request with the request's caller:
 * through the gateways that is the owner (they send OWNER_TOKEN), a service calling directly
 * sees its own and its granted folders. Without a token only `_service { sdl }` answers.
 */
final class FileSchema
{
    public function __construct(
        private readonly Files $files,
        private readonly FileRecords $records,
        private readonly AccessRules $access,
        private readonly DriveConnection $drive,
        private readonly DriveClient $driveClient,
        private readonly LoggerInterface $logger,
        private readonly string $schemaDir,
        private readonly string $storageName,
    ) {
    }

    public function admin(?Caller $caller): Subgraph
    {
        $sdl = (string) file_get_contents($this->schemaDir . '/admin.graphql');
        $who = static fn (): Caller => $caller ?? throw new GraphQLUserError('Unauthenticated: no valid identity token.');

        return new Subgraph($sdl, [
            'Query.files' => fn ($root, array $args): array => $this->page($who(), $args, false),
            'Query.deletedFiles' => fn ($root, array $args): array => $this->page($who(), $args, true),
            'Query.file' => fn ($root, array $args): ?array => $this->visible($who(), $this->records->findById((string) $args['id'])),
            'Query.fileByPath' => fn ($root, array $args): ?array => $this->visible($who(), ($path = Path::parseFile((string) $args['path'])) === null ? null : $this->records->findByPath($path)),
            'Query.folders' => fn (): array => $this->records->folders($this->access->readableFolders($who())),
            'Query.drive' => fn (): array => $this->driveStatus($who()),
            'Query.drivePicker' => fn (): ?array => $this->picker($who()),
            'Mutation.deleteFile' => fn ($root, array $args): array => self::filePayload(fn (): array => $this->files->deleteById($who(), (string) $args['id']), ['id']),
            'Mutation.restoreFile' => fn ($root, array $args): array => self::filePayload(fn (): array => $this->files->restore($who(), (string) $args['id']), ['id']),
            'Mutation.deleteDirectory' => fn ($root, array $args): array => $this->deleteDirectory($who(), (string) $args['path']),
            'Mutation.scanDrive' => fn (): array => $this->scanDrive($who()),
            'Mutation.addFromDrive' => fn ($root, array $args): array => $this->addFromDrive($who(), array_values(array_map('strval', (array) $args['driveFileIds'])), (string) $args['directory']),
            'Mutation.connectGoogleDrive' => fn ($root, array $args): array => $this->connect($who(), (string) $args['code'], (string) $args['redirectUri'], (string) $args['codeVerifier']),
            'Mutation.disconnectGoogleDrive' => fn (): array => $this->disconnect($who()),
        ], [
            'File' => fn (array $key): ?array => $caller === null ? null : $this->visible($caller, $this->records->findById((string) $key['id'])),
        ], $this->logger);
    }

    /**
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function page(Caller $caller, array $args, bool $deleted): array
    {
        $first = Page::first(is_int($args['first'] ?? null) ? $args['first'] : null);
        $folder = is_string($args['folder'] ?? null) ? $args['folder'] : null;
        $readable = $this->access->readableFolders($caller);
        if ($folder !== null && !$this->access->mayRead($caller, $folder)) {
            throw new GraphQLUserError(sprintf('No access to the folder "%s".', $folder));
        }
        $result = $this->records->page($readable, $folder, is_string($args['prefix'] ?? null) ? $args['prefix'] : null, Page::decodeCursor(is_string($args['after'] ?? null) ? $args['after'] : null), $first + 1, $deleted);

        return Page::build($result['rows'], $first, $result['total']);
    }

    /**
     * @param ?array<string, mixed> $file
     * @return ?array<string, mixed>
     */
    private function visible(Caller $caller, ?array $file): ?array
    {
        return $file !== null && $this->access->mayRead($caller, (string) $file['folder']) ? $file : null;
    }

    /** @return array<string, mixed> */
    private function driveStatus(Caller $caller): array
    {
        if (!$caller->isOwner()) {
            throw new GraphQLUserError('Only the owner sees the Drive connection.');
        }

        return ['storage' => $this->storageName, ...$this->drive->status()];
    }

    /** @return ?array{accessToken: string, expiresAt: string} */
    private function picker(Caller $caller): ?array
    {
        if (!$caller->isOwner()) {
            throw new GraphQLUserError('Only the owner uses the Drive picker.');
        }
        if ($this->storageName !== 'google-drive' || !$this->driveClient->isConnected()) {
            return null;
        }
        $token = $this->driveClient->pickerToken();

        return ['accessToken' => $token['accessToken'], 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', $token['expiresAt'])];
    }

    /** @return array{path: ?string, userErrors: list<array<string, mixed>>} */
    private function deleteDirectory(Caller $caller, string $path): array
    {
        try {
            $directory = Path::parse($path) ?? throw FilesError::invalidPath($path);
            $this->files->deleteDirectory($caller, $directory);

            return ['path' => $directory->value, 'userErrors' => []];
        } catch (FilesError $error) {
            return ['path' => null, 'userErrors' => [self::userError($error, ['path'])]];
        }
    }

    /**
     * @param list<string> $driveIds
     * @return array{added: list<array<string, mixed>>, userErrors: list<array<string, mixed>>}
     */
    private function addFromDrive(Caller $caller, array $driveIds, string $directory): array
    {
        try {
            $results = $this->files->addFromDrive($caller, $driveIds, Path::parse($directory) ?? throw FilesError::invalidPath($directory));
        } catch (FilesError $error) {
            return ['added' => [], 'userErrors' => [self::userError($error, ['directory'])]];
        }

        return ['added' => array_map(static fn (array $result): array => [
            'driveFileId' => $result['driveId'],
            'files' => $result['files'],
            'userErrors' => $result['error'] === null ? [] : [self::userError($result['error'], ['driveFileIds'])],
        ], $results), 'userErrors' => []];
    }

    /** @return array{added: list<array<string, mixed>>, skipped: int, userErrors: list<array<string, mixed>>} */
    private function scanDrive(Caller $caller): array
    {
        try {
            return [...$this->files->scanDrive($caller), 'userErrors' => []];
        } catch (FilesError $error) {
            return ['added' => [], 'skipped' => 0, 'userErrors' => [self::userError($error, [])]];
        }
    }

    /**
     * @param list<string> $path
     * @return array{path: list<string>, code: string, message: string}
     */
    private static function userError(FilesError $error, array $path): array
    {
        return ['path' => $path, 'code' => strtoupper($error->errorCode), 'message' => $error->getMessage()];
    }

    /** @return array<string, mixed> */
    private function connect(Caller $caller, string $code, string $redirectUri, string $codeVerifier): array
    {
        if (!$caller->isOwner()) {
            return ['drive' => null, 'userErrors' => [['path' => null, 'code' => 'FORBIDDEN', 'message' => 'Only the owner connects Google Drive.']]];
        }
        try {
            $this->driveClient->connect($code, $redirectUri, $codeVerifier);
        } catch (\RuntimeException $e) {
            return ['drive' => null, 'userErrors' => [['path' => ['code'], 'code' => 'GOOGLE_REFUSED', 'message' => $e->getMessage()]]];
        }

        return ['drive' => $this->driveStatus($caller), 'userErrors' => []];
    }

    /** @return array<string, mixed> */
    private function disconnect(Caller $caller): array
    {
        if (!$caller->isOwner()) {
            return ['drive' => null, 'userErrors' => [['path' => null, 'code' => 'FORBIDDEN', 'message' => 'Only the owner disconnects Google Drive.']]];
        }
        $this->drive->forget();

        return ['drive' => $this->driveStatus($caller), 'userErrors' => []];
    }

    /**
     * @param callable(): array<string, mixed> $change
     * @param list<string> $path
     * @return array{file: ?array<string, mixed>, userErrors: list<array<string, mixed>>}
     */
    private static function filePayload(callable $change, array $path): array
    {
        try {
            return ['file' => $change(), 'userErrors' => []];
        } catch (FilesError $error) {
            return ['file' => null, 'userErrors' => [['path' => $path, 'code' => strtoupper($error->errorCode), 'message' => $error->getMessage()]]];
        }
    }
}
