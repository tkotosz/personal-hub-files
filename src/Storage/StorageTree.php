<?php

declare(strict_types=1);

namespace App\Storage;

use App\Files\Path;

/**
 * The hub's folder tree as the storage holds it now, for the scan that finds what the owner
 * changed by hand (Google Drive: files added, moved, renamed, trashed or deleted in the Drive
 * app). Only inside the hub's own root folder: nothing outside it is listed or touched.
 */
interface StorageTree
{
    /** The hub's root folder: the one the service made, or found by its name; null when there is none yet (or no tree, local disk). */
    public function root(): ?string;

    /**
     * The objects directly in one of the hub's folders (the root or a folder remembered from it).
     *
     * @return list<StoredObject>
     * @throws OutsideHubFolder when the folder is not one of the hub's
     */
    public function children(string $folderRef): array;

    /** Remembers a folder found in the hub's tree as the hub's directory `$directory`. */
    public function rememberFolder(Path $directory, string $folderRef): void;

    /** @return list<string> the hub's folders as remembered, without the root */
    public function folders(): array;

    /**
     * Forgets folders of the hub that a scan did not find any more (deleted or moved out by hand).
     *
     * @param list<string> $gone
     */
    public function forgetFolders(array $gone): void;

    /**
     * Where one of the hub's objects is now, when a scan did not find it in the hub's tree.
     *
     * @throws OutsideHubFolder when it is not one of the hub's objects
     */
    public function whereIs(string $ref): ObjectWhereabouts;
}
