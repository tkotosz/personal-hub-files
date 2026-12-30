<?php

declare(strict_types=1);

namespace App\Tests\Support;

use DateTimeImmutable;
use Psr\Clock\ClockInterface;
use PersonalHub\Sdk\Connections\Connections;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

/**
 * A small stand-in for the Google Drive API calls the files service makes (token, folders,
 * resumable uploads, metadata, parents, trash, children, the root by name), kept in memory, with
 * full Drive access (scope `drive`): the service sees everything, also what the owner changes by
 * hand. `ownedByOthers` marks a file someone else owns: Drive refuses to trash a folder holding
 * one (the answer Drive gives, checked on 2026-12-13). Every API call is logged in `calls`.
 */
final class FakeDrive
{
    /** @var array<string, array{name: string, mimeType: string, parents: list<string>, trashed: bool, size: int, sha256: string, md5?: string, ownedByOthers: bool}> */
    public array $files = [];
    /** @var list<string> "METHOD path" of every Drive API call */
    public array $calls = [];
    /** What the token endpoint answers as the granted scope (Google may grant less than asked). */
    public string $grantedScope = 'https://www.googleapis.com/auth/drive';

    /** The Google account the token belongs to (Drive's about). */
    public string $account = 'owner@example.com';

    /** A new access token each time it changes: files checks each new token's account. */
    public string $accessToken = 'fake-access-token';
    /** @var array<string, \Closure(): void> called once after the children of a folder were listed, by its id: what happens while a scan runs */
    public array $afterListing = [];
    /** @var array<string, array<string, mixed>> */
    private array $sessions = [];
    private int $next = 0;

    public function client(): MockHttpClient
    {
        return new MockHttpClient(fn (string $method, string $url, array $options): MockResponse => $this->answer($method, $url, $options));
    }

    /** A folder the owner made by hand (in My Drive when `$parent` is 'root'). */
    public function folderByHand(string $parent, string $name): string
    {
        $id = 'hand-dir-' . ++$this->next;
        $this->files[$id] = ['name' => $name, 'mimeType' => 'application/vnd.google-apps.folder', 'parents' => [$parent], 'trashed' => false, 'size' => 0, 'sha256' => '', 'ownedByOthers' => false];

        return $id;
    }

    /** A file the owner put somewhere by hand (in the Drive app). */
    public function fileByHand(string $parent, string $name, string $content = 'x', string $mimeType = 'text/plain', bool $ownedByOthers = false): string
    {
        $id = 'hand-' . ++$this->next;
        $google = str_starts_with($mimeType, 'application/vnd.google-apps.');
        $this->files[$id] = ['name' => $name, 'mimeType' => $mimeType, 'parents' => [$parent], 'trashed' => false, 'size' => $google ? 0 : strlen($content), 'sha256' => $google ? '' : hash('sha256', $content), 'ownedByOthers' => $ownedByOthers];

        return $id;
    }

    /** A file a Google Takeout put there: Drive knows only its MD5. */
    public function fileOfATakeout(string $parent, string $name, string $content): string
    {
        $id = $this->fileByHand($parent, $name, $content, 'application/x-zip');
        $this->files[$id]['sha256'] = '';
        $this->files[$id]['md5'] = md5($content);

        return $id;
    }

    /** The owner moves or renames something in the Drive app. */
    public function moveByHand(string $id, string $parent, ?string $name = null): void
    {
        $this->files[$id]['parents'] = [$parent];
        $this->files[$id]['name'] = $name ?? $this->files[$id]['name'];
    }

    public function trashByHand(string $id, bool $trashed = true): void
    {
        $this->files[$id]['trashed'] = $trashed;
    }

    public function deleteByHand(string $id): void
    {
        unset($this->files[$id]);
    }

    /** @param array<string, mixed> $options */
    private function answer(string $method, string $url, array $options): MockResponse
    {
        $parts = parse_url($url);
        parse_str($parts['query'] ?? '', $query);
        $path = $parts['path'] ?? '';
        $body = is_string($options['body'] ?? null) ? $options['body'] : '';
        $json = $body === '' ? [] : (array) json_decode($body, true);
        if (str_contains($url, 'googleapis.com/drive') || str_contains($url, 'googleapis.com/upload')) {
            $this->calls[] = $method . ' ' . $path;
        }

        if (str_contains($url, 'oauth2.googleapis.com/token')) {
            return self::json(['access_token' => 'fake-access-token', 'expires_in' => 3600, 'refresh_token' => 'fake-refresh-token', 'scope' => $this->grantedScope]);
        }
        if ($path === '/drive/v3/about') {
            return self::json(['user' => ['emailAddress' => $this->account]]);
        }
        if (str_starts_with($path, '/upload/drive/v3/files')) {
            $id = $method === 'POST' ? 'f-' . ++$this->next : substr($path, strlen('/upload/drive/v3/files/'));
            $this->sessions['s' . $this->next] = ['id' => $id, 'meta' => $json];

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
                'trashed' => false, 'size' => strlen($body), 'sha256' => hash('sha256', $body), 'ownedByOthers' => false,
            ];

            return self::json(['id' => $id], 200);
        }
        if ($method === 'GET' && $path === '/drive/v3/files') {
            $q = (string) ($query['q'] ?? '');
            $files = $this->search($q);
            foreach ($this->afterListing as $folder => $happens) {
                if (str_starts_with($q, "'$folder' in parents")) {
                    unset($this->afterListing[$folder]);
                    $happens();
                }
            }

            return self::json(['files' => $files]);
        }
        $id = rawurldecode(substr($path, strlen('/drive/v3/files/')));
        if ($method === 'POST' && $path === '/drive/v3/files') {
            $id = 'dir-' . ++$this->next;
            $this->files[$id] = ['name' => (string) $json['name'], 'mimeType' => (string) $json['mimeType'], 'parents' => array_values((array) ($json['parents'] ?? ['root'])), 'trashed' => false, 'size' => 0, 'sha256' => '', 'ownedByOthers' => false];

            return self::json(['id' => $id]);
        }
        if ($method === 'POST' && str_ends_with($id, '/copy')) {
            $source = $this->files[substr($id, 0, -5)];
            $copy = 'f-' . ++$this->next;
            $this->files[$copy] = ['name' => (string) $json['name'], 'parents' => array_values((array) $json['parents'])] + $source;

            return self::json(['id' => $copy]);
        }
        if (!isset($this->files[$id])) {
            return self::json(['error' => ['code' => 404, 'message' => 'File not found']], 404);
        }
        $file = $this->files[$id];
        if ($method === 'GET') {
            return self::json(self::described($id, $file));
        }
        if ($method === 'DELETE') {
            unset($this->files[$id]);

            return new MockResponse('', ['http_code' => 204]);
        }
        // PATCH
        if (($json['trashed'] ?? null) === true) {
            foreach ($this->files as $childId => $child) {
                if ($child['ownedByOthers'] && in_array($id, $child['parents'], true)) {
                    return self::json(['error' => ['code' => 403, 'message' => sprintf('The user has not granted the app 1 write access to the child file %s, which would be affected by the operation on the parent file %s.', $childId, $id)]], 403);
                }
            }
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

    /** @return list<array<string, mixed>> the files a `q` matches: `'<id>' in parents …` or `name = '<name>' and 'root' in parents …` */
    private function search(string $q): array
    {
        $found = [];
        if (preg_match("/^name = '(.+)' and 'root' in parents/", $q, $m) === 1) {
            foreach ($this->files as $id => $file) {
                if ($file['name'] === $m[1] && in_array('root', $file['parents'], true) && !$file['trashed'] && $file['mimeType'] === 'application/vnd.google-apps.folder') {
                    $found[] = ['id' => $id];
                }
            }

            return $found;
        }
        preg_match("/^'(.+)' in parents/", $q, $m);
        foreach ($this->files as $id => $file) {
            if (in_array($m[1] ?? '', $file['parents'], true) && !$file['trashed']) {
                $found[] = self::described((string) $id, $file);
            }
        }

        return $found;
    }

    /**
     * @param array{name: string, mimeType: string, parents: list<string>, trashed: bool, size: int, sha256: string, md5?: string, ownedByOthers: bool} $file
     * @return array<string, mixed>
     */
    private static function described(string $id, array $file): array
    {
        $checksums = array_filter(['sha256Checksum' => $file['sha256'], 'md5Checksum' => $file['md5'] ?? '']);

        return ['id' => $id, 'name' => $file['name'], 'mimeType' => $file['mimeType'], 'parents' => $file['parents'], 'trashed' => $file['trashed']]
            + ($checksums === [] ? [] : ['size' => (string) $file['size']] + $checksums);
    }

    /** @param array<string, mixed> $data */
    private static function json(array $data, int $status = 200): MockResponse
    {
        return new MockResponse((string) json_encode($data), ['http_code' => $status, 'response_headers' => ['Content-Type' => 'application/json']]);
    }

    /**
     * personal-hub's connections service as files' Drive token comes from it: the current access
     * token with the scope granted (the SDK's client, answered here).
     */
    public function connections(): Connections
    {
        return new Connections(new MockHttpClient(fn (): MockResponse => self::json([
            'kind' => 'oauth2',
            'accessToken' => $this->accessToken,
            // expiring now: the SDK keeps nothing, so a test's new token or account is seen at once
            'expiresAt' => gmdate('Y-m-d\\TH:i:s.000\\Z'),
            'scopes' => [$this->grantedScope],
        ])), 'files.test', new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable();
            }
        });
    }
}
