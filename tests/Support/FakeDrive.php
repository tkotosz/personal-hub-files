<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A small stand-in for the Google Drive API calls the files service makes (token, folders,
 * resumable uploads, metadata, parents, trash), kept in memory. `foreign` marks files the owner
 * added by hand: the service may not touch them, and Drive refuses to trash a folder holding one,
 * as the real Drive does (answer checked against Drive on 2026-12-13).
 */
final class FakeDrive
{
    /** @var array<string, array{name: string, mimeType: string, parents: list<string>, trashed: bool, size: int, sha256: string, foreign: bool, movable: bool}> */
    public array $files = [];
    /** @var list<string> folders the owner granted with drive.item (picked as a folder): their contents are visible */
    public array $granted = [];
    /** @var array<string, array<string, mixed>> */
    private array $sessions = [];
    private int $next = 0;

    public function client(): MockHttpClient
    {
        return new MockHttpClient(fn (string $method, string $url, array $options): MockResponse => $this->answer($method, $url, $options));
    }

    /** A file the owner keeps somewhere in their own Drive (not created by the service). */
    public function ownersFile(string $name, string $mimeType, string $content, bool $movable = true): string
    {
        $id = 'own-' . ++$this->next;
        $this->files[$id] = ['name' => $name, 'mimeType' => $mimeType, 'parents' => ['owners-folder'], 'trashed' => false, 'size' => strlen($content), 'sha256' => hash('sha256', $content), 'foreign' => false, 'movable' => $movable];

        return $id;
    }

    /** A file the owner dropped by hand into one of the service's folders. */
    public function droppedInto(string $folderId, string $name): string
    {
        $id = 'hand-' . ++$this->next;
        $this->files[$id] = ['name' => $name, 'mimeType' => 'text/plain', 'parents' => [$folderId], 'trashed' => false, 'size' => 1, 'sha256' => hash('sha256', 'x'), 'foreign' => true, 'movable' => false];

        return $id;
    }

    /** An owner's folder somewhere in their Drive. */
    public function ownersFolder(string $name, string $parent = 'owners-folder'): string
    {
        $id = 'own-dir-' . ++$this->next;
        $this->files[$id] = ['name' => $name, 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => [$parent], 'trashed' => false, 'size' => 0, 'sha256' => '', 'foreign' => false, 'movable' => false];

        return $id;
    }

    /** A file the owner keeps in one of their folders (visible to the service only through a grant). */
    public function ownersFileIn(string $folderId, string $name, string $content): string
    {
        $id = 'own-' . ++$this->next;
        $this->files[$id] = ['name' => $name, 'mimeType' => 'text/plain', 'parents' => [$folderId], 'trashed' => false, 'size' => strlen($content), 'sha256' => hash('sha256', $content), 'foreign' => true, 'movable' => false];

        return $id;
    }

    /** Whether the service may see a file: its own, or inside a folder the owner granted. */
    private function visible(string $id): bool
    {
        $file = $this->files[$id] ?? null;
        if ($file === null) {
            return false;
        }
        if (!$file['foreign'] || in_array($id, $this->granted, true)) {
            return true;
        }
        foreach ($file['parents'] as $parent) {
            if (in_array($parent, $this->granted, true) || (isset($this->files[$parent]) && $this->files[$parent]['foreign'] === false && $this->grantedAbove($parent))) {
                return true;
            }
        }

        return false;
    }

    private function grantedAbove(string $id): bool
    {
        if (in_array($id, $this->granted, true)) {
            return true;
        }
        foreach ($this->files[$id]['parents'] ?? [] as $parent) {
            if ($this->grantedAbove($parent)) {
                return true;
            }
        }

        return false;
    }

    /** @param array<string, mixed> $options */
    private function answer(string $method, string $url, array $options): MockResponse
    {
        $parts = parse_url($url);
        parse_str($parts['query'] ?? '', $query);
        $path = $parts['path'] ?? '';
        $body = is_string($options['body'] ?? null) ? $options['body'] : '';
        $json = $body === '' ? [] : (array) json_decode($body, true);

        if (str_contains($url, 'oauth2.googleapis.com/token')) {
            return self::json(['access_token' => 'fake-access-token', 'expires_in' => 3600]);
        }
        if (str_starts_with($path, '/upload/drive/v3/files')) {
            $id = $method === 'POST' ? 'f-' . ++$this->next : substr($path, strlen('/upload/drive/v3/files/'));
            $this->sessions['s' . $this->next] = ['id' => $id, 'meta' => $json, 'type' => (string) ($options['normalized_headers']['x-upload-content-type'][0] ?? '')];

            return new MockResponse('', ['http_code' => 200, 'response_headers' => ['Location' => 'https://upload.fake/session/s' . $this->next]]);
        }
        if (str_starts_with($url, 'https://upload.fake/session/')) {
            $session = $this->sessions[basename($path)];
            $id = (string) $session['id'];
            $meta = (array) $session['meta'];
            $this->files[$id] = [
                'name' => (string) ($meta['name'] ?? $this->files[$id]['name'] ?? ''),
                'mimeType' => 'application/octet-stream',
                'parents' => isset($meta['parents']) ? array_values((array) $meta['parents']) : ($this->files[$id]['parents'] ?? []),
                'trashed' => false, 'size' => strlen($body), 'sha256' => hash('sha256', $body), 'foreign' => false, 'movable' => true,
            ];

            return self::json(['id' => $id], 200);
        }
        if ($method === 'GET' && $path === '/drive/v3/files') {
            preg_match("/^'(.+)' in parents/", (string) ($query['q'] ?? ''), $m);
            $children = [];
            foreach ($this->files as $childId => $child) {
                if (in_array($m[1] ?? '', $child['parents'], true) && !$child['trashed'] && $this->visible((string) $childId)) {
                    $children[] = ['id' => $childId, 'name' => $child['name'], 'mimeType' => $child['mimeType']]
                        + ($child['sha256'] === '' ? [] : ['size' => (string) $child['size'], 'sha256Checksum' => $child['sha256']]);
                }
            }

            return self::json(['files' => $children]);
        }
        $id = rawurldecode(substr($path, strlen('/drive/v3/files/')));
        if ($method === 'POST' && $path === '/drive/v3/files') {
            $id = 'dir-' . ++$this->next;
            $this->files[$id] = ['name' => (string) $json['name'], 'mimeType' => (string) $json['mimeType'], 'parents' => array_values((array) ($json['parents'] ?? [])), 'trashed' => false, 'size' => 0, 'sha256' => '', 'foreign' => false, 'movable' => true];

            return self::json(['id' => $id]);
        }
        if (!isset($this->files[$id])) {
            return self::json(['error' => ['code' => 404, 'message' => 'File not found']], 404);
        }
        $file = $this->files[$id];
        if ($method === 'GET') {
            return self::json(['id' => $id, 'name' => $file['name'], 'mimeType' => $file['mimeType'], 'parents' => $file['parents'], 'trashed' => $file['trashed']]
                + ($file['sha256'] === '' ? [] : ['size' => (string) $file['size'], 'sha256Checksum' => $file['sha256']]));
        }
        if ($method === 'DELETE') {
            unset($this->files[$id]);

            return new MockResponse('', ['http_code' => 204]);
        }
        // PATCH
        if (($json['trashed'] ?? null) === true) {
            foreach ($this->files as $childId => $child) {
                if ($child['foreign'] && in_array($id, $child['parents'], true)) {
                    return self::json(['error' => ['code' => 403, 'message' => sprintf('The user has not granted the app 1 write access to the child file %s, which would be affected by the operation on the parent file %s.', $childId, $id)]], 403);
                }
            }
        }
        if (isset($query['addParents']) && !$file['movable']) {
            return self::json(['error' => ['code' => 403, 'message' => 'Insufficient permissions for the specified parent.']], 403);
        }
        if (isset($json['trashed'])) {
            $this->files[$id]['trashed'] = (bool) $json['trashed'];
        }
        if (isset($json['name'])) {
            $this->files[$id]['name'] = (string) $json['name'];
        }
        if (isset($query['addParents'])) {
            $remove = explode(',', (string) ($query['removeParents'] ?? ''));
            $this->files[$id]['parents'] = array_values(array_unique([...array_diff($file['parents'], $remove), (string) $query['addParents']]));
        }

        return self::json(['id' => $id]);
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data, int $status = 200): MockResponse
    {
        return new MockResponse((string) json_encode($data), ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/json']]);
    }
}
