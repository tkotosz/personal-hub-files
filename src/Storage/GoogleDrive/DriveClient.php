<?php

declare(strict_types=1);

namespace App\Storage\GoogleDrive;

use Symfony\Component\HttpClient\Response\StreamWrapper;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * The few Drive API calls the files service makes, over plain HTTP: access tokens from the
 * owner's refresh token, JSON calls, resumable uploads, streamed reads. The connection has full
 * Drive access (scope `drive`); GoogleDriveStorage keeps every call inside the hub's root folder.
 */
final class DriveClient
{
    public const API = 'https://www.googleapis.com/drive/v3';
    /** Full Drive access: the scan must see files the owner adds to the hub's folder by hand. */
    public const SCOPE = 'https://www.googleapis.com/auth/drive';
    private const UPLOAD = 'https://www.googleapis.com/upload/drive/v3';
    private const TOKEN = 'https://oauth2.googleapis.com/token';
    private const CHUNK = 16 * 1024 * 1024;

    private ?string $accessToken = null;
    private int $expiresAt = 0;

    public function __construct(
        private readonly HttpClientInterface $http,
        private readonly DriveConnection $connection,
        private readonly string $clientId,
        private readonly string $clientSecret,
    ) {
    }

    public function isConnected(): bool
    {
        return $this->connection->refreshToken() !== null;
    }

    /**
     * Trades an authorization code (from the admin app's Google login, with PKCE) for a refresh
     * token, and remembers it with the account's email address. Refused when Google granted less
     * than full Drive access (the owner can untick it on the consent screen).
     */
    public function connect(string $code, string $redirectUri, string $codeVerifier): string
    {
        $answer = $this->http->request('POST', self::TOKEN, ['body' => [
            'code' => $code, 'client_id' => $this->clientId, 'client_secret' => $this->clientSecret,
            'redirect_uri' => $redirectUri, 'grant_type' => 'authorization_code', 'code_verifier' => $codeVerifier,
        ]])->toArray(false);
        $refreshToken = $answer['refresh_token'] ?? null;
        if (!is_string($refreshToken)) {
            throw new \RuntimeException('Google gave no refresh token: ' . (is_string($answer['error_description'] ?? null) ? $answer['error_description'] : (is_string($answer['error'] ?? null) ? $answer['error'] : 'no reason')));
        }
        $granted = explode(' ', is_string($answer['scope'] ?? null) ? $answer['scope'] : '');
        if (!in_array(self::SCOPE, $granted, true)) {
            throw new \RuntimeException('Google Drive was connected without full access: the hub needs "See, edit, create and delete all of your Google Drive files" to see what you add to its folder by hand. Connect again and allow it.');
        }
        $this->accessToken = is_string($answer['access_token'] ?? null) ? $answer['access_token'] : null;
        $this->expiresAt = time() + (is_int($answer['expires_in'] ?? null) ? $answer['expires_in'] : 0) - 60;
        $about = $this->http->request('GET', self::API . '/about?fields=user(emailAddress)', ['auth_bearer' => $this->accessToken])->toArray(false);
        $account = is_array($about['user'] ?? null) && is_string($about['user']['emailAddress'] ?? null) ? $about['user']['emailAddress'] : null;
        $this->connection->save($refreshToken, $account);

        return $account ?? '';
    }

    /**
     * @param array<string, mixed>|null $json
     * @param array<string, string> $query
     * @return array<string, mixed>
     */
    public function call(string $method, string $path, ?array $json = null, array $query = []): array
    {
        $response = $this->http->request($method, self::API . $path, array_filter([
            'auth_bearer' => $this->accessToken(),
            'json' => $json,
            'query' => $query,
        ], static fn ($v) => $v !== null && $v !== []));
        $status = $response->getStatusCode();
        if ($status === 204 || ($method === 'DELETE' && $status === 404)) {
            return [];
        }
        if ($status >= 300) {
            $body = $response->getContent(false);
            throw new DriveApiError($status, $body, sprintf('Google Drive: %s %s answered %d: %s', $method, $path, $status, mb_substr($body, 0, 300)));
        }

        return $response->toArray();
    }

    /**
     * Uploads a local file in chunks: a new file (`$fileId` null, with `$metadata` naming it and
     * its parent) or new content for an existing one. Returns the file's id.
     *
     * @param array<string, mixed> $metadata
     */
    public function upload(string $localFile, string $mediaType, array $metadata, ?string $fileId): string
    {
        $size = (int) filesize($localFile);
        $session = $this->http->request($fileId === null ? 'POST' : 'PATCH', self::UPLOAD . '/files' . ($fileId === null ? '' : '/' . rawurlencode($fileId)), [
            'auth_bearer' => $this->accessToken(),
            'query' => ['uploadType' => 'resumable', 'fields' => 'id'],
            'headers' => ['X-Upload-Content-Type' => $mediaType, 'X-Upload-Content-Length' => (string) $size],
            'json' => $metadata,
        ]);
        if ($session->getStatusCode() !== 200) {
            throw new \RuntimeException(sprintf('Google Drive: could not start an upload (%d): %s', $session->getStatusCode(), mb_substr($session->getContent(false), 0, 300)));
        }
        $location = $session->getHeaders()['location'][0] ?? null;
        if (!is_string($location)) {
            throw new \RuntimeException('Google Drive: no upload address.');
        }
        $handle = fopen($localFile, 'rb');
        if ($handle === false) {
            throw new \RuntimeException(sprintf('Could not read %s.', $localFile));
        }
        try {
            $start = 0;
            do {
                $chunk = $size === 0 ? '' : (string) fread($handle, self::CHUNK);
                $end = $start + strlen($chunk) - 1;
                $response = $this->http->request('PUT', $location, [
                    'headers' => ['Content-Range' => $size === 0 ? 'bytes */0' : sprintf('bytes %d-%d/%d', $start, $end, $size)],
                    'body' => $chunk,
                ]);
                $status = $response->getStatusCode();
                $start = $end + 1;
            } while ($status === 308 && $start < $size);
            if ($status !== 200 && $status !== 201) {
                throw new \RuntimeException(sprintf('Google Drive: upload answered %d: %s', $status, mb_substr($response->getContent(false), 0, 300)));
            }
            $id = $response->toArray()['id'] ?? null;
            if (!is_string($id)) {
                throw new \RuntimeException('Google Drive: the upload gave no file id.');
            }

            return $id;
        } finally {
            fclose($handle);
        }
    }

    /** @return resource the file's content from `$range` (`bytes=…`), streamed */
    public function download(string $fileId, ?string $range)
    {
        $response = $this->http->request('GET', self::API . '/files/' . rawurlencode($fileId), [
            'auth_bearer' => $this->accessToken(),
            'query' => ['alt' => 'media'],
            'headers' => $range === null ? [] : ['Range' => $range],
            'buffer' => false,
        ]);
        $status = $response->getStatusCode();
        if ($status !== 200 && $status !== 206) {
            throw new \RuntimeException(sprintf('Google Drive: reading %s answered %d.', $fileId, $status));
        }

        return StreamWrapper::createResource($response, $this->http);
    }

    private function accessToken(): string
    {
        if ($this->accessToken !== null && time() < $this->expiresAt) {
            return $this->accessToken;
        }
        $refreshToken = $this->connection->refreshToken();
        if ($refreshToken === null) {
            throw new \RuntimeException('Google Drive is not connected (connect it in the admin app).');
        }
        $response = $this->http->request('POST', self::TOKEN, ['body' => [
            'client_id' => $this->clientId, 'client_secret' => $this->clientSecret,
            'refresh_token' => $refreshToken, 'grant_type' => 'refresh_token',
        ]]);
        $answer = $response->toArray(false);
        if (!is_string($answer['access_token'] ?? null)) {
            $error = 'Google refused the refresh token: ' . (is_string($answer['error'] ?? null) ? $answer['error'] : (string) $response->getStatusCode());
            $this->connection->recordError($error);
            throw new \RuntimeException($error);
        }
        $this->connection->recordError(null);
        $this->accessToken = $answer['access_token'];
        $this->expiresAt = time() + (is_int($answer['expires_in'] ?? null) ? $answer['expires_in'] : 3600) - 60;

        return $this->accessToken;
    }
}
