<?php

declare(strict_types=1);

namespace App\Http;

use App\Files\FilesError;
use Symfony\Component\HttpFoundation\Request;

/** Copies a request body to a local file, hashing it on the way, within a size limit. */
final class Spool
{
    private const CHUNK = 1 << 20;

    public function __construct(private readonly string $spoolDirectory)
    {
    }

    /** @return array{0: string, 1: string, 2: int} the local file, its sha256 and size */
    public function body(Request $request, int $maxBytes): array
    {
        $declared = $request->headers->get('Content-Length');
        if ($declared !== null && (int) $declared > $maxBytes) {
            throw FilesError::tooLarge($maxBytes);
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
                if ($size > $maxBytes) {
                    throw FilesError::tooLarge($maxBytes);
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
}
