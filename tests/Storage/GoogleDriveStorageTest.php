<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Access\AccessRules;
use App\Files\FileRecords;
use App\Files\Files;
use App\Files\SearchDocuments;
use App\Files\Path;
use App\Storage\ByteRange;
use App\Storage\GoogleDrive\DriveClient;
use App\Storage\GoogleDrive\DriveConnection;
use App\Storage\GoogleDrive\GoogleDriveStorage;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpClient\MockHttpClient;
use Psr\Clock\ClockInterface;
use PersonalHub\Sdk\Connections\Connections;
use Tkotosz\CloudEventsOutbox\EventRecorder;

/**
 * Against the real Google Drive, only when DRIVE_TEST_CLIENT_ID, DRIVE_TEST_CLIENT_SECRET and
 * DRIVE_TEST_REFRESH_TOKEN are set (`make test-drive`; a refresh token with full Drive access,
 * scope `drive`). Works under a root folder of its own, `personal-hub-test-k`, never anywhere
 * else, and deletes it at the end.
 */
final class GoogleDriveStorageTest extends KernelTestCase
{
    public function testTheWholeLifeOfAnObject(): void
    {
        $accessToken = getenv('DRIVE_TEST_ACCESS_TOKEN');
        if (!is_string($accessToken) || $accessToken === '') {
            self::markTestSkipped('No Google Drive access token (make test-drive).');
        }
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        $db->beginTransaction();
        $connection = new DriveConnection($db);
        // the token as connections would give it, for this run only
        $connections = new Connections(new MockHttpClient(new MockResponse((string) json_encode([
            'kind' => 'oauth2',
            'accessToken' => $accessToken,
            'expiresAt' => null,
            'scopes' => [DriveClient::SCOPE],
        ]))), 'files.test', new class implements ClockInterface {
            public function now(): \DateTimeImmutable
            {
                return new \DateTimeImmutable();
            }
        });
        $drive = new DriveClient(HttpClient::create(), $connection, $connections);
        $storage = new GoogleDriveStorage($drive, $db, 'personal-hub-test-k');
        $local = (string) tempnam(sys_get_temp_dir(), 'drive');
        try {
            // 20 MiB and a bit: more than one 16 MiB chunk of the resumable upload.
            $content = random_bytes(20 * 1024 * 1024 + 123);
            file_put_contents($local, $content);
            $sha = hash('sha256', $content);
            $video = Path::parseFile('test/videos/a.bin') ?? throw new \LogicException();
            $moved = Path::parseFile('test/moved/b.bin') ?? throw new \LogicException();
            $ref = $storage->put($video, $local, 'application/octet-stream', null);
            self::assertSame($sha, hash('sha256', (string) stream_get_contents($storage->open($ref, $sha, null))));
            self::assertSame(substr($content, 1000, 500), stream_get_contents($storage->open($ref, $sha, new ByteRange(1000, 1499))));

            file_put_contents($local, 'small new content');
            self::assertSame($ref, $storage->put($video, $local, 'text/plain', $ref));
            self::assertSame('small new content', stream_get_contents($storage->open($ref, '', null)));

            self::assertSame($ref, $storage->move($ref, $moved));
            $copy = $storage->copy($ref, Path::parseFile('test/copies/c.bin') ?? throw new \LogicException());
            self::assertNotSame($ref, $copy);
            self::assertSame('small new content', stream_get_contents($storage->open($copy, '', null)));

            $storage->trash($ref);
            $storage->untrash($ref, $moved);
            $storage->delete($copy);
            self::assertSame('ok', $storage->status());

            // The scan: a file added "by hand" (straight through the Drive API, as the Drive app
            // would) into the hub's folder is found; one moved out of the folder is gone.
            $container = self::getContainer();
            $files = new Files($db, $storage, $container->get(FileRecords::class), $container->get(AccessRules::class), $container->get(EventRecorder::class), $connection, $storage, $container->get(SearchDocuments::class));
            $files->scan();
            $folder = (string) $db->fetchOne("SELECT drive_id FROM drive_folders WHERE path = 'test/moved'");
            file_put_contents($local, 'added by hand');
            $hand = ['id' => $drive->upload($local, 'text/plain', ['name' => 'by hand.txt', 'parents' => [$folder]], null)];
            $scan = $files->scan();
            self::assertSame(['test/moved/by hand.txt'], array_column($scan['added'], 'path'));
            self::assertSame($hand['id'], $db->fetchOne("SELECT storage_ref FROM files WHERE path = 'test/moved/by hand.txt'"));
        } finally {
            unlink($local);
            $root = $db->fetchOne("SELECT drive_id FROM drive_folders WHERE path = ''");
            if (is_string($root)) {
                $drive->call('DELETE', '/files/' . rawurlencode($root));
            }
            $db->rollBack();
        }
    }
}
