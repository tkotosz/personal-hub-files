<?php

declare(strict_types=1);

namespace App\Files;

/** A request the files service refuses, with the contract's error code and HTTP status. */
final class FilesError extends \RuntimeException
{
    private const STATUS = [
        'invalid_path' => 400, 'unauthenticated' => 401, 'forbidden' => 403, 'not_found' => 404,
        'conflict' => 409, 'folder_has_foreign_files' => 409, 'not_supported' => 409, 'left_storage' => 409,
        'precondition_failed' => 412, 'too_large' => 413, 'range' => 416,
    ];

    private function __construct(public readonly string $errorCode, string $message)
    {
        parent::__construct($message);
    }

    public function status(): int
    {
        return self::STATUS[$this->errorCode];
    }

    public static function invalidPath(string $path): self
    {
        return new self('invalid_path', sprintf('"%s" is not a valid path.', mb_substr($path, 0, 200)));
    }

    public static function unauthenticated(): self
    {
        return new self('unauthenticated', 'No valid identity token.');
    }

    /** An upload URL whose token is unknown, used or expired. */
    public static function uploadRefused(): self
    {
        return new self('unauthenticated', 'This upload URL is unknown, used or expired: ask for a new one.');
    }

    public static function forbidden(string $folder): self
    {
        return new self('forbidden', sprintf('No access to the folder "%s".', $folder));
    }

    public static function notFound(string $what): self
    {
        return new self('not_found', sprintf('%s not found.', $what));
    }

    public static function conflict(string $message): self
    {
        return new self('conflict', $message);
    }

    /** The directory's Drive folder holds files the owner added by hand, which the hub may not touch. */
    public static function folderHasForeignFiles(string $message): self
    {
        return new self('folder_has_foreign_files', $message);
    }

    /** The file was moved out of the hub's Drive folder, or deleted for good, in Drive by hand. */
    public static function leftStorage(string $path): self
    {
        return new self('left_storage', sprintf('"%s" was moved out of the hub\'s Google Drive folder or deleted for good in Drive by hand: it cannot be restored here (move it back into the folder in Drive; the next scan finds it).', $path));
    }

    public static function notSupported(string $message): self
    {
        return new self('not_supported', $message);
    }

    public static function preconditionFailed(string $message): self
    {
        return new self('precondition_failed', $message);
    }

    public static function tooLarge(int $maxBytes): self
    {
        return new self('too_large', sprintf('Files may have at most %d bytes.', $maxBytes));
    }

    public static function range(): self
    {
        return new self('range', 'The requested range is outside the file.');
    }
}
