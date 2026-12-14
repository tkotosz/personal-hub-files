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
use App\Uploads\UploadGrants;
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
        private readonly UploadGrants $grants,
        private readonly LoggerInterface $logger,
        private readonly string $schemaDir,
        private readonly string $storageName,
        private readonly string $uploadUrl,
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
            'Query.directory' => fn ($root, array $args): ?array => $this->directory($who(), (string) $args['path']),
            'Directory.directories' => fn (array $directory): array => $this->records->subdirectories(self::path($directory)),
            'Directory.files' => fn (array $directory, array $args): array => $this->filesIn(self::path($directory), $args),
            'Query.drive' => fn (): array => $this->driveStatus($who()),
            'Mutation.deleteFile' => fn ($root, array $args): array => self::filePayload(fn (): array => $this->files->deleteById($who(), (string) $args['id']), ['id']),
            'Mutation.restoreFile' => fn ($root, array $args): array => self::filePayload(fn (): array => $this->files->restore($who(), (string) $args['id']), ['id']),
            'Mutation.moveFile' => fn ($root, array $args): array => self::filePayload(fn (): array => $this->files->moveById($who(), (string) $args['id'], (string) $args['to'], ($args['overwrite'] ?? false) === true), ['to']),
            'Mutation.createUploadUrl' => fn ($root, array $args): array => $this->createUploadUrl($who(), (string) $args['name'], is_string($args['mediaType'] ?? null) ? $args['mediaType'] : null),
            'Mutation.createDirectory' => fn ($root, array $args): array => $this->createDirectory($who(), (string) $args['path']),
            'Mutation.deleteDirectory' => fn ($root, array $args): array => $this->deleteDirectory($who(), (string) $args['path']),
            'Mutation.scanDrive' => fn (): array => $this->scanDrive($who()),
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

    /** @return ?array{path: string, name: string, folder: string} */
    private function directory(Caller $caller, string $path): ?array
    {
        $directory = Path::parse($path);
        if ($directory === null || !$this->access->mayRead($caller, $directory->folder()) || !$this->records->directoryExists($directory)) {
            return null;
        }

        return FileRecords::directory($directory->value);
    }

    /** @param array<string, mixed> $directory a Directory as the resolvers return it */
    private static function path(array $directory): Path
    {
        return Path::parse((string) $directory['path']) ?? throw new \LogicException('A directory with an invalid path.');
    }

    /**
     * Files of a directory by name; the cursor is the last path (base64url), opaque to clients.
     *
     * @param array<string, mixed> $args
     * @return array<string, mixed>
     */
    private function filesIn(Path $directory, array $args): array
    {
        $first = Page::first(is_int($args['first'] ?? null) ? $args['first'] : null);
        $after = is_string($args['after'] ?? null) ? base64_decode(strtr($args['after'], '-_', '+/'), true) : null;
        $result = $this->records->filesIn($directory, is_string($after) ? $after : null, $first + 1);
        $nodes = array_slice($result['rows'], 0, $first);
        $last = $nodes === [] ? null : (string) $nodes[array_key_last($nodes)]['path'];

        return [
            'nodes' => $nodes,
            'pageInfo' => [
                'hasNextPage' => count($result['rows']) > $first,
                'endCursor' => $last === null ? null : rtrim(strtr(base64_encode($last), '+/', '-_'), '='),
            ],
            'totalCount' => $result['total'],
        ];
    }

    /** @return array{directory: ?array<string, mixed>, userErrors: list<array<string, mixed>>} */
    private function createDirectory(Caller $caller, string $path): array
    {
        try {
            $directory = Path::parse($path) ?? throw FilesError::invalidPath($path);
            $this->files->createDirectory($caller, $directory);

            return ['directory' => FileRecords::directory($directory->value), 'userErrors' => []];
        } catch (FilesError $error) {
            return ['directory' => null, 'userErrors' => [self::userError($error, ['path'])]];
        }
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

    /** @return array{upload: ?array{url: string, path: string, expiresAt: string}, userErrors: list<array<string, mixed>>} */
    private function createUploadUrl(Caller $caller, string $name, ?string $mediaType): array
    {
        if (!$caller->isOwner()) {
            return ['upload' => null, 'userErrors' => [['path' => null, 'code' => 'FORBIDDEN', 'message' => 'Only the owner makes upload URLs.']]];
        }
        if ($this->uploadUrl === '') {
            return ['upload' => null, 'userErrors' => [['path' => null, 'code' => 'NOT_CONFIGURED', 'message' => 'Uploads are not set up here (FILES_UPLOAD_URL is empty).']]];
        }
        try {
            $grant = $this->grants->create($name, $mediaType);
        } catch (FilesError $error) {
            return ['upload' => null, 'userErrors' => [self::userError($error, ['name'])]];
        }

        return ['upload' => [
            'url' => rtrim($this->uploadUrl, '/') . '/' . $grant['token'],
            'path' => $grant['path'],
            'expiresAt' => $grant['expiresAt']->format(\DateTimeInterface::ATOM),
        ], 'userErrors' => []];
    }

    /** @return array<string, mixed> */
    private function scanDrive(Caller $caller): array
    {
        try {
            return [...$this->files->scanDrive($caller), 'userErrors' => []];
        } catch (FilesError $error) {
            return ['added' => [], 'moved' => 0, 'removed' => 0, 'restored' => 0, 'skipped' => 0, 'userErrors' => [self::userError($error, [])]];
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
