<?php

declare(strict_types=1);

namespace App\Storage;

use App\Files\Path;

/** The local disk has no tree the owner changes by hand: there is nothing to scan. */
final class NoStorageTree implements StorageTree
{
    public function root(): ?string
    {
        return null;
    }

    public function children(string $folderRef): array
    {
        throw new OutsideHubFolder($folderRef);
    }

    public function rememberFolder(Path $directory, string $folderRef): void
    {
    }

    public function folders(): array
    {
        return [];
    }

    public function forgetFolders(array $gone): void
    {
    }

    public function whereIs(string $ref): ObjectWhereabouts
    {
        throw new OutsideHubFolder($ref);
    }
}
