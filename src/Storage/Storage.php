<?php

declare(strict_types=1);

namespace App\Storage;

use App\Files\Path;

/**
 * Where the bytes live. The service's database keeps paths, ids and metadata; a storage keeps
 * the bytes under a reference it chooses (`ref`). Adapters: local disk (the local stand-in)
 * and Google Drive. Soft delete is the database's; trash and untrash let a storage that has a
 * trash of its own (Drive) show it there too.
 */
interface Storage
{
    /**
     * Stores the content of a local file for `$path`: a new object, or the object `$ref` with
     * its content replaced (and renamed to the path's name). Returns the object's reference.
     */
    public function put(Path $path, string $localFile, string $mediaType, ?string $ref): string;

    /**
     * Opens an object for reading, from the range's start to its end (or the whole object).
     * `$sha256` names the content, so a cache can tell versions apart.
     *
     * @return resource
     */
    public function open(string $ref, string $sha256, ?ByteRange $range);

    public function trash(string $ref): void;

    public function untrash(string $ref): void;

    /** Removes an object for good. */
    public function delete(string $ref): void;

    /** Gives an object a new path; returns its (possibly new) reference. */
    public function move(string $ref, Path $to): string;

    /** Copies an object to a new path; returns the copy's reference. */
    public function copy(string $ref, Path $to): string;

    /** 'ok', or why the storage cannot be used now (for /health). */
    public function status(): string;
}
