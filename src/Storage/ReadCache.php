<?php

declare(strict_types=1);

namespace App\Storage;

use App\Files\Path;

/**
 * Keeps recently used content on the service's own disk (its cache volume), named by sha256, so
 * a file read twice is fetched from the storage once. What is written is kept too. Least
 * recently used content goes first when the cache is over its size. Anything in it may be
 * deleted at any time.
 */
final class ReadCache implements Storage
{
    public function __construct(
        private readonly Storage $storage,
        private readonly string $directory,
        private readonly int $maxBytes,
    ) {
    }

    public function put(Path $path, string $localFile, string $mediaType, ?string $ref): string
    {
        $ref = $this->storage->put($path, $localFile, $mediaType, $ref);
        $sha256 = hash_file('sha256', $localFile);
        if ($sha256 !== false && $this->ensureDirectory()) {
            @copy($localFile, $this->file($sha256) . '.part') && @rename($this->file($sha256) . '.part', $this->file($sha256));
            $this->prune();
        }

        return $ref;
    }

    public function open(string $ref, string $sha256, ?ByteRange $range)
    {
        $cached = $this->file($sha256);
        if (!is_file($cached) && $this->ensureDirectory()) {
            $this->fill($ref, $sha256, $cached);
        }
        if (is_file($cached)) {
            $stream = @fopen($cached, 'rb');
            if ($stream !== false) {
                @touch($cached);
                if ($range !== null) {
                    fseek($stream, $range->start);
                }

                return $stream;
            }
        }

        return $this->storage->open($ref, $sha256, $range);
    }

    public function trash(string $ref): void
    {
        $this->storage->trash($ref);
    }

    public function untrash(string $ref, Path $path): void
    {
        $this->storage->untrash($ref, $path);
    }

    public function trashDirectory(Path $directory): void
    {
        $this->storage->trashDirectory($directory);
    }

    public function describeForeign(string $ref): ForeignObject
    {
        return $this->storage->describeForeign($ref);
    }

    public function adopt(string $ref, Path $path): string
    {
        return $this->storage->adopt($ref, $path);
    }

    public function children(string $folderRef): array
    {
        return $this->storage->children($folderRef);
    }

    public function rootRef(): ?string
    {
        return $this->storage->rootRef();
    }

    public function rememberFolder(Path $directory, string $folderRef): void
    {
        $this->storage->rememberFolder($directory, $folderRef);
    }

    public function delete(string $ref): void
    {
        $this->storage->delete($ref);
    }

    public function move(string $ref, Path $to): string
    {
        return $this->storage->move($ref, $to);
    }

    public function copy(string $ref, Path $to): string
    {
        return $this->storage->copy($ref, $to);
    }

    public function status(): string
    {
        return $this->storage->status();
    }

    /** Downloads the whole object into the cache; checks its sha256 before keeping it. */
    private function fill(string $ref, string $sha256, string $cached): void
    {
        $temporary = $cached . '.' . bin2hex(random_bytes(4)) . '.part';
        $source = $this->storage->open($ref, $sha256, null);
        $target = @fopen($temporary, 'wb');
        if ($target === false) {
            fclose($source);

            return;
        }
        $hash = hash_init('sha256');
        while (!feof($source)) {
            $chunk = fread($source, 1 << 20);
            if ($chunk === false || ($chunk === '' && feof($source))) {
                break;
            }
            hash_update($hash, $chunk);
            fwrite($target, $chunk);
        }
        fclose($source);
        fclose($target);
        if (hash_final($hash) === $sha256) {
            rename($temporary, $cached);
            $this->prune();
        } else {
            @unlink($temporary);
        }
    }

    private function prune(): void
    {
        $files = [];
        $total = 0;
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            if (str_ends_with($file, '.part') || !is_file($file)) {
                continue;
            }
            $size = (int) filesize($file);
            $files[] = ['file' => $file, 'size' => $size, 'used' => (int) filemtime($file)];
            $total += $size;
        }
        usort($files, static fn (array $a, array $b): int => $a['used'] <=> $b['used']);
        foreach ($files as $entry) {
            if ($total <= $this->maxBytes) {
                break;
            }
            @unlink($entry['file']);
            $total -= $entry['size'];
        }
    }

    private function file(string $sha256): string
    {
        return $this->directory . '/' . preg_replace('/[^0-9a-f]/', '', $sha256);
    }

    private function ensureDirectory(): bool
    {
        return is_dir($this->directory) || @mkdir($this->directory, 0o770, true) || is_dir($this->directory);
    }
}
