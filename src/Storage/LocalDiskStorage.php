<?php

declare(strict_types=1);

namespace App\Storage;

use App\Files\Path;
use Symfony\Component\Uid\Uuid;

/**
 * The local stand-in for Google Drive: every object is a file named by a random id in one
 * directory (a volume). Paths live only in the service's database, so moving changes nothing
 * here, and trash is the database's soft delete.
 */
final class LocalDiskStorage implements Storage
{
    public function __construct(private readonly string $directory)
    {
    }

    public function put(Path $path, string $localFile, string $mediaType, ?string $ref): string
    {
        $ref ??= Uuid::v7()->toRfc4122();
        $this->ensureDirectory();
        $temporary = $this->file($ref) . '.part';
        if (!copy($localFile, $temporary) || !rename($temporary, $this->file($ref))) {
            throw new \RuntimeException(sprintf('Could not store %s in %s.', $path->value, $this->directory));
        }

        return $ref;
    }

    public function open(string $ref, string $sha256, ?ByteRange $range)
    {
        $stream = @fopen($this->file($ref), 'rb');
        if ($stream === false) {
            throw new \RuntimeException(sprintf('Object %s is missing from %s.', $ref, $this->directory));
        }
        if ($range !== null) {
            fseek($stream, $range->start);
        }

        return $stream;
    }

    public function trash(string $ref): void
    {
    }

    public function untrash(string $ref, Path $path): void
    {
    }

    public function trashDirectory(Path $directory): void
    {
    }

    public function describeForeign(string $ref): ForeignObject
    {
        throw new CannotAdopt('Files are on the local disk here: there is no Google Drive to add from.');
    }

    public function adopt(string $ref, Path $path): string
    {
        throw new CannotAdopt('Files are on the local disk here: there is no Google Drive to add from.');
    }

    public function children(string $folderRef): array
    {
        throw new CannotAdopt('Files are on the local disk here: there is no Google Drive to add from.');
    }

    public function rootRef(): ?string
    {
        return null;
    }

    public function rememberFolder(Path $directory, string $folderRef): void
    {
    }

    public function delete(string $ref): void
    {
        if (is_file($this->file($ref))) {
            unlink($this->file($ref));
        }
    }

    public function move(string $ref, Path $to): string
    {
        return $ref;
    }

    public function copy(string $ref, Path $to): string
    {
        $copy = Uuid::v7()->toRfc4122();
        if (!copy($this->file($ref), $this->file($copy))) {
            throw new \RuntimeException(sprintf('Could not copy object %s.', $ref));
        }

        return $copy;
    }

    public function status(): string
    {
        $this->ensureDirectory();

        return is_writable($this->directory) ? 'ok' : 'not writable';
    }

    private function file(string $ref): string
    {
        if (preg_match('/^[0-9a-f-]{36}$/', $ref) !== 1) {
            throw new \InvalidArgumentException('Not a local object reference.');
        }

        return $this->directory . '/' . $ref;
    }

    private function ensureDirectory(): void
    {
        if (!is_dir($this->directory) && !@mkdir($this->directory, 0o770, true) && !is_dir($this->directory)) {
            throw new \RuntimeException(sprintf('Could not create %s.', $this->directory));
        }
    }
}
