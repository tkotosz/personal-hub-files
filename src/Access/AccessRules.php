<?php

declare(strict_types=1);

namespace App\Access;

/**
 * Who may read and write which folder: a service its own folder, and the shared folders granted
 * by its labels (collected by personal-hub's bin/compose-schema into a JSON file); the owner
 * every folder. The file is read again when it changes.
 */
final class AccessRules
{
    /** @var array<string, array{read: list<string>, write: list<string>}> */
    private array $grants = [];
    private ?string $loadedVersion = null;

    public function __construct(private readonly string $accessFile)
    {
    }

    public function mayRead(Caller $caller, string $folder): bool
    {
        if ($caller->isOwner() || $caller->name === $folder) {
            return true;
        }
        $grant = $this->grantOf($caller->name);

        return in_array($folder, $grant['write'], true) || in_array($folder, $grant['read'], true) || in_array('*', $grant['read'], true);
    }

    public function mayWrite(Caller $caller, string $folder): bool
    {
        // `*` is for reading only.
        return $caller->isOwner() || $caller->name === $folder || in_array($folder, $this->grantOf($caller->name)['write'], true);
    }

    /** @return list<string> the folders a caller may read, `*` meaning every folder */
    public function readableFolders(Caller $caller): array
    {
        if ($caller->isOwner()) {
            return ['*'];
        }
        $grant = $this->grantOf($caller->name);

        return array_values(array_unique([$caller->name, ...$grant['read'], ...$grant['write']]));
    }

    /** @return array{read: list<string>, write: list<string>} */
    private function grantOf(string $service): array
    {
        $this->reloadIfChanged();

        return $this->grants[$service] ?? ['read' => [], 'write' => []];
    }

    private function reloadIfChanged(): void
    {
        clearstatcache(true, $this->accessFile);
        $version = is_file($this->accessFile) ? filemtime($this->accessFile) . ':' . filesize($this->accessFile) : 'missing';
        if ($version === $this->loadedVersion) {
            return;
        }
        $this->loadedVersion = $version;
        $this->grants = [];
        if ($version === 'missing') {
            return;
        }
        $data = json_decode((string) file_get_contents($this->accessFile), true);
        $services = is_array($data) && is_array($data['services'] ?? null) ? $data['services'] : [];
        foreach ($services as $name => $grant) {
            if (!is_string($name) || !is_array($grant)) {
                continue;
            }
            $this->grants[$name] = ['read' => self::folders($grant['read'] ?? []), 'write' => self::folders($grant['write'] ?? [])];
        }
    }

    /** @return list<string> */
    private static function folders(mixed $list): array
    {
        return is_array($list) ? array_values(array_filter($list, static fn ($folder): bool => is_string($folder) && $folder !== '')) : [];
    }
}
