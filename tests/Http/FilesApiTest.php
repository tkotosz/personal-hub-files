<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Access\CallerTokens;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * The HTTP API as contract/files.md (personal-hub) describes it, with the local-disk storage and
 * the real database; each test runs in a transaction that is rolled back. Callers: the owner,
 * `wornways` (reads activities/), `activities` (writes activities/), `stranger` (no grants).
 */
final class FilesApiTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $db;
    private CallerTokens $tokens;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->tokens = self::getContainer()->get(CallerTokens::class);
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        parent::tearDown();
    }

    /** @param array<string, string> $headers */
    private function send(string $method, string $uri, string $caller = 'owner', ?string $body = null, array $headers = []): Response
    {
        $server = ['HTTP_AUTHORIZATION' => 'Bearer ' . $this->tokens->tokenFor($caller)];
        foreach ($headers as $name => $value) {
            $server[$name === 'Content-Type' ? 'CONTENT_TYPE' : 'HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
        }
        $this->client->request($method, $uri, [], [], $server, $body);

        return $this->client->getResponse();
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data, (string) $response->getContent());

        return $data;
    }

    private function body(): string
    {
        return (string) $this->client->getInternalResponse()->getContent();
    }

    public function testCreateReadReplaceAndTheEvents(): void
    {
        $created = $this->send('PUT', '/files/owner-notes/2026/hello.txt', 'owner', 'hello drive', ['Content-Type' => 'text/plain; charset=utf-8']);
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $file = $this->json($created);
        self::assertSame(['id', 'path', 'size', 'mediaType', 'sha256', 'createdAt', 'updatedAt'], array_keys($file));
        self::assertSame('owner-notes/2026/hello.txt', $file['path']);
        self::assertSame(11, $file['size']);
        self::assertSame('text/plain', $file['mediaType']);
        self::assertSame(hash('sha256', 'hello drive'), $file['sha256']);

        $read = $this->send('GET', '/files/owner-notes/2026/hello.txt');
        self::assertSame(200, $read->getStatusCode());
        self::assertSame('hello drive', $this->body());
        self::assertSame('11', $read->headers->get('Content-Length'));
        self::assertSame('"' . hash('sha256', 'hello drive') . '"', $read->headers->get('ETag'));
        self::assertSame($file['id'], $read->headers->get('X-File-Id'));
        self::assertSame('bytes', $read->headers->get('Accept-Ranges'));

        // No media type given: application/octet-stream.
        $replaced = $this->send('PUT', '/files/owner-notes/2026/hello.txt', 'owner', 'hello again!', ['Content-Type' => '']);
        self::assertSame(200, $replaced->getStatusCode());
        self::assertSame($file['id'], $this->json($replaced)['id']);
        self::assertSame('application/octet-stream', $this->json($replaced)['mediaType']);
        $this->send('GET', '/ids/' . $file['id']);
        self::assertSame('hello again!', $this->body());

        self::assertSame(412, $this->send('PUT', '/files/owner-notes/2026/hello.txt', 'owner', 'x', ['If-None-Match' => '*'])->getStatusCode());
        self::assertSame(['files.file.created', 'files.file.updated'], $this->events($file['id']));
    }

    public function testAFileWithoutASha256HasItsMd5AsETag(): void
    {
        $file = $this->json($this->send('PUT', '/files/owner-notes/part.zip', 'owner', 'a part'));
        $this->db->executeStatement('UPDATE files SET sha256 = NULL, md5 = ? WHERE id = ?', [md5('a part'), $file['id']]);

        $read = $this->send('GET', '/files/owner-notes/part.zip');

        self::assertSame('a part', $this->body());
        self::assertSame('"' . md5('a part') . '"', $read->headers->get('ETag'));
        self::assertSame('', $this->json($this->send('GET', '/list/owner-notes'))['items'][0]['sha256']);
    }

    public function testTheEventsNameWhoDidIt(): void
    {
        $path = '/files/owner-notes/who.txt';
        $id = $this->json($this->send('PUT', $path, 'owner', 'one', ['X-Hub-Client' => 'admin-app']))['id'];
        $this->send('PUT', $path, 'owner', 'two', ['X-Hub-Client' => 'claude']);
        $this->send('PUT', $path, 'owner', 'three');

        self::assertSame(['owner', 'claude', null], $this->db->fetchFirstColumn(
            "SELECT body::jsonb->>'actor' FROM messenger_messages WHERE queue_name = 'outbox'"
            . " AND body::jsonb->>'subject' = ? AND body::jsonb->>'type' LIKE 'files.file.%' ORDER BY id",
            [$id],
        ));
    }

    public function testEachChangeSendsTheFilesSearchDocument(): void
    {
        $file = $this->json($this->send('PUT', '/files/owner-notes/2026/Ősz túra.txt', 'owner', 'x'));
        $document = $this->lastSearchDocument($file['id']);
        self::assertSame('file', $document['type']);
        self::assertSame($file['id'], $document['id']);
        self::assertSame('Ősz túra.txt', $document['title']);
        self::assertSame('owner-notes 2026', $document['text']);
        self::assertSame('/browse?path=owner-notes%2F2026&file=' . $file['id'], $document['link']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $document['date']);

        $this->send('POST', '/move', 'owner', (string) json_encode(['from' => 'owner-notes/2026/Ősz túra.txt', 'to' => 'owner-notes/kept.txt']));
        self::assertSame('kept.txt', $this->lastSearchDocument($file['id'])['title']);
        $this->send('DELETE', '/files/owner-notes/kept.txt');

        self::assertSame(
            ['files.file.created', 'files.searchDocument.updated', 'files.file.moved', 'files.searchDocument.updated', 'files.file.deleted', 'files.searchDocument.deleted'],
            $this->allEvents($file['id']),
        );
        self::assertSame(['type' => 'file', 'id' => $file['id']], $this->lastSearchDocument($file['id']));
    }

    public function testAFileRenamedToANameLeftOutOfSearchIsNoLongerFound(): void
    {
        $file = $this->json($this->send('PUT', '/files/owner-notes/Őszi kör.txt', 'owner', 'x'));
        self::assertSame('Őszi kör.txt', $this->lastSearchDocument($file['id'])['title']);

        $this->send('POST', '/move', 'owner', (string) json_encode(['from' => 'owner-notes/Őszi kör.txt', 'to' => 'owner-notes/Őszi kör.GPX']));

        self::assertSame(
            ['files.file.created', 'files.searchDocument.updated', 'files.file.moved', 'files.searchDocument.deleted'],
            $this->allEvents($file['id']),
        );
        self::assertSame(['type' => 'file', 'id' => $file['id']], $this->lastSearchDocument($file['id']));
    }

    /** The names FILES_SEARCH_LEAVE_OUT leaves out here (phpunit.dist.xml): `*.gpx, *.fit.gz,export-*`, beside a folder. */
    public function testOnlyTheNamesLeftOutAreNotSentToSearch(): void
    {
        foreach (['ride.gpx' => false, 'ride.fit.gz' => false, 'Export-2026.csv' => false, 'my export-2026.csv' => true, 'gpx' => true, 'ride.gz' => true] as $name => $found) {
            $file = $this->json($this->send('PUT', "/files/owner-notes/export-2026/$name", 'owner', 'x'));

            self::assertSame($found, array_key_exists('title', $this->lastSearchDocument($file['id'])), $name);
        }
    }

    /** The folder FILES_SEARCH_LEAVE_OUT leaves out here (phpunit.dist.xml): `owner-notes/Originals/*`. */
    public function testAFolderLeftOutIsNotSentToSearchWithAllBelowIt(): void
    {
        foreach (['originals/lake.jpg' => false, 'originals/2026/07/lake.jpg' => false, 'originals.txt' => true, 'trip/originals/lake.jpg' => true] as $path => $found) {
            $file = $this->json($this->send('PUT', "/files/owner-notes/$path", 'owner', 'x'));

            self::assertSame($found, array_key_exists('title', $this->lastSearchDocument($file['id'])), $path);
        }
    }

    public function testAFileMovedOutOfAFolderLeftOutIsFoundAgain(): void
    {
        $file = $this->json($this->send('PUT', '/files/owner-notes/originals/lake.jpg', 'owner', 'x'));

        $this->send('POST', '/move', 'owner', (string) json_encode(['from' => 'owner-notes/originals/lake.jpg', 'to' => 'owner-notes/lake.jpg']));

        self::assertSame('lake.jpg', $this->lastSearchDocument($file['id'])['title']);
    }

    public function testRangesAndHead(): void
    {
        $this->send('PUT', '/files/owner-notes/digits.txt', 'owner', '0123456789');
        $part = $this->send('GET', '/files/owner-notes/digits.txt', 'owner', null, ['Range' => 'bytes=2-5']);
        self::assertSame(206, $part->getStatusCode());
        self::assertSame('2345', $this->body());
        self::assertSame('bytes 2-5/10', $part->headers->get('Content-Range'));
        self::assertSame('4', $part->headers->get('Content-Length'));

        $this->send('GET', '/files/owner-notes/digits.txt', 'owner', null, ['Range' => 'bytes=-3']);
        self::assertSame('789', $this->body());

        $outside = $this->send('GET', '/files/owner-notes/digits.txt', 'owner', null, ['Range' => 'bytes=10-']);
        self::assertSame(416, $outside->getStatusCode());
        self::assertSame('bytes */10', $outside->headers->get('Content-Range'));

        $head = $this->send('HEAD', '/files/owner-notes/digits.txt');
        self::assertSame(200, $head->getStatusCode());
        self::assertSame('10', $head->headers->get('Content-Length'));
        self::assertSame(404, $this->send('HEAD', '/files/owner-notes/missing.txt')->getStatusCode());
    }

    public function testListingShallowDeepAndPaged(): void
    {
        foreach (['owner-notes/a.txt', 'owner-notes/b/c.txt', 'owner-notes/b/d/e.txt'] as $path) {
            $this->send('PUT', '/files/' . $path, 'owner', 'x');
        }
        $this->send('PUT', '/directories/owner-notes/empty');

        $shallow = $this->json($this->send('GET', '/list/owner-notes'));
        self::assertSame([['file', 'owner-notes/a.txt'], ['directory', 'owner-notes/b'], ['directory', 'owner-notes/empty']], self::entries($shallow['items']));
        self::assertNull($shallow['next']);

        $deep = $this->json($this->send('GET', '/list/owner-notes?deep=true'));
        self::assertSame([
            ['file', 'owner-notes/a.txt'], ['directory', 'owner-notes/b'], ['file', 'owner-notes/b/c.txt'],
            ['directory', 'owner-notes/b/d'], ['file', 'owner-notes/b/d/e.txt'], ['directory', 'owner-notes/empty'],
        ], self::entries($deep['items']));

        $first = $this->json($this->send('GET', '/list/owner-notes?deep=true&limit=4'));
        self::assertCount(4, $first['items']);
        $second = $this->json($this->send('GET', '/list/owner-notes?deep=true&limit=4&after=' . $first['next']));
        self::assertSame([['file', 'owner-notes/b/d/e.txt'], ['directory', 'owner-notes/empty']], self::entries($second['items']));
        self::assertNull($second['next']);

        self::assertSame(404, $this->send('GET', '/list/owner-notes/nothing-here')->getStatusCode());
    }

    public function testMoveKeepsTheIdAndCopyMakesANewOne(): void
    {
        $id = $this->json($this->send('PUT', '/files/owner-notes/a.txt', 'owner', 'abc'))['id'];
        $moved = $this->send('POST', '/move', 'owner', (string) json_encode(['from' => 'owner-notes/a.txt', 'to' => 'owner-notes/sub/b.txt']));
        self::assertSame(200, $moved->getStatusCode(), (string) $moved->getContent());
        self::assertSame($id, $this->json($moved)['id']);
        self::assertSame(404, $this->send('HEAD', '/files/owner-notes/a.txt')->getStatusCode());

        $copy = $this->json($this->send('POST', '/copy', 'owner', (string) json_encode(['from' => 'owner-notes/sub/b.txt', 'to' => 'owner-notes/c.txt'])));
        self::assertNotSame($id, $copy['id']);
        $this->send('GET', '/files/owner-notes/c.txt');
        self::assertSame('abc', $this->body());

        self::assertSame(409, $this->send('POST', '/copy', 'owner', (string) json_encode(['from' => 'owner-notes/c.txt', 'to' => 'owner-notes/sub/b.txt']))->getStatusCode());
        self::assertSame(['files.file.created', 'files.file.moved'], $this->events($id));
    }

    public function testTheFilePathHeaderCarriesAnyNamePercentEncoded(): void
    {
        $created = $this->json($this->send('PUT', '/files/' . rawurlencode('owner-notes') . '/' . rawurlencode('Ősz túra 2026.gpx'), 'owner', 'x'));
        self::assertSame('owner-notes/Ősz túra 2026.gpx', $created['path']);
        $head = $this->send('HEAD', '/ids/' . $created['id']);
        self::assertSame('owner-notes/%C5%90sz%20t%C3%BAra%202026.gpx', $head->headers->get('X-File-Path'));
        self::assertSame('owner-notes/Ősz túra 2026.gpx', implode('/', array_map('rawurldecode', explode('/', (string) $head->headers->get('X-File-Path')))));
        $this->send('GET', '/files/owner-notes/' . rawurlencode('Ősz túra 2026.gpx'));
        self::assertSame('owner-notes/%C5%90sz%20t%C3%BAra%202026.gpx', $this->client->getResponse()->headers->get('X-File-Path'));
    }

    public function testOverwriteReplacesTheTargetAndKeepsItRestorable(): void
    {
        $source = $this->json($this->send('PUT', '/files/owner-notes/new.txt', 'owner', 'new'))['id'];
        $target = $this->json($this->send('PUT', '/files/owner-notes/old.txt', 'owner', 'old'))['id'];
        self::assertSame(409, $this->send('POST', '/move', 'owner', (string) json_encode(['from' => 'owner-notes/new.txt', 'to' => 'owner-notes/old.txt']))->getStatusCode());

        $moved = $this->send('POST', '/move', 'owner', (string) json_encode(['from' => 'owner-notes/new.txt', 'to' => 'owner-notes/old.txt', 'overwrite' => true]));
        self::assertSame(200, $moved->getStatusCode(), (string) $moved->getContent());
        self::assertSame($source, $this->json($moved)['id']);
        $this->send('GET', '/files/owner-notes/old.txt');
        self::assertSame('new', $this->body());
        self::assertSame(['files.file.created', 'files.file.deleted'], $this->events($target));
        self::assertNotNull($this->db->fetchOne('SELECT deleted_at FROM files WHERE id = ?', [$target]), 'the replaced file is soft-deleted, restorable');

        $this->send('PUT', '/files/owner-notes/other.txt', 'owner', 'other');
        $copy = $this->send('POST', '/copy', 'owner', (string) json_encode(['from' => 'owner-notes/other.txt', 'to' => 'owner-notes/old.txt', 'overwrite' => true]));
        self::assertSame(200, $copy->getStatusCode(), (string) $copy->getContent());
        $this->send('GET', '/files/owner-notes/old.txt');
        self::assertSame('other', $this->body());

        // Onto itself: nothing happens.
        $same = $this->send('POST', '/move', 'owner', (string) json_encode(['from' => 'owner-notes/old.txt', 'to' => 'owner-notes/old.txt', 'overwrite' => true]));
        self::assertSame(200, $same->getStatusCode());
        $this->send('GET', '/files/owner-notes/old.txt');
        self::assertSame('other', $this->body());
    }

    public function testDirectoriesAndFilesDoNotOverlap(): void
    {
        self::assertSame(201, $this->send('PUT', '/directories/owner-notes/x/y')->getStatusCode());
        self::assertSame(200, $this->send('PUT', '/directories/owner-notes/x/y')->getStatusCode());
        self::assertSame(200, $this->send('HEAD', '/directories/owner-notes/x')->getStatusCode());
        self::assertSame(409, $this->send('PUT', '/files/owner-notes/x', 'owner', 'a file where a directory is')->getStatusCode());
        $this->send('PUT', '/files/owner-notes/f.txt', 'owner', 'f');
        self::assertSame(409, $this->send('PUT', '/files/owner-notes/f.txt/g.txt', 'owner', 'under a file')->getStatusCode());

        $this->send('PUT', '/files/owner-notes/x/y/z.txt', 'owner', 'z');
        self::assertSame(204, $this->send('DELETE', '/directories/owner-notes/x')->getStatusCode());
        self::assertSame(404, $this->send('HEAD', '/directories/owner-notes/x')->getStatusCode());
        self::assertSame(404, $this->send('HEAD', '/files/owner-notes/x/y/z.txt')->getStatusCode());
        self::assertSame(404, $this->send('DELETE', '/directories/owner-notes/x')->getStatusCode());
    }

    public function testDeleteIsSoft(): void
    {
        $id = $this->json($this->send('PUT', '/files/owner-notes/gone.txt', 'owner', 'bye'))['id'];
        self::assertSame(204, $this->send('DELETE', '/files/owner-notes/gone.txt')->getStatusCode());
        self::assertSame(404, $this->send('GET', '/files/owner-notes/gone.txt')->getStatusCode());
        self::assertSame(404, $this->send('GET', '/ids/' . $id)->getStatusCode());
        self::assertNotNull($this->db->fetchOne('SELECT deleted_at FROM files WHERE id = ?', [$id]));
        self::assertSame(404, $this->send('DELETE', '/files/owner-notes/gone.txt')->getStatusCode());
        // The path is free again.
        self::assertSame(201, $this->send('PUT', '/files/owner-notes/gone.txt', 'owner', 'again')->getStatusCode());
    }

    public function testAServiceReachesItsOwnAndItsGrantedFoldersOnly(): void
    {
        self::assertSame(201, $this->send('PUT', '/files/wornways/videos/v.mp4', 'wornways', 'video', ['Content-Type' => 'video/mp4'])->getStatusCode());
        self::assertSame(201, $this->send('PUT', '/files/activities/2026/ride.fit', 'activities', 'fit')->getStatusCode());

        // wornways reads activities/ but may not write it.
        self::assertSame(200, $this->send('GET', '/files/activities/2026/ride.fit', 'wornways')->getStatusCode());
        $refused = $this->send('PUT', '/files/activities/2026/other.fit', 'wornways', 'x');
        self::assertSame(403, $refused->getStatusCode());
        self::assertSame('forbidden', $this->json($refused)['error']);
        self::assertSame(403, $this->send('DELETE', '/files/activities/2026/ride.fit', 'wornways')->getStatusCode());

        // A service without grants sees only its own folder; shares (`*`) reads everything, writes nothing.
        self::assertSame(403, $this->send('GET', '/files/wornways/videos/v.mp4', 'stranger')->getStatusCode());
        self::assertSame(403, $this->send('GET', '/list/activities', 'stranger')->getStatusCode());
        self::assertSame(200, $this->send('GET', '/files/wornways/videos/v.mp4', 'shares')->getStatusCode());
        self::assertSame(403, $this->send('PUT', '/files/wornways/videos/x.mp4', 'shares', 'x')->getStatusCode());

        // Moving out of a folder needs write access to both.
        self::assertSame(403, $this->send('POST', '/move', 'wornways', (string) json_encode(['from' => 'wornways/videos/v.mp4', 'to' => 'activities/v.mp4']))->getStatusCode());
        // Copying needs read access to the source.
        self::assertSame(200, $this->send('POST', '/copy', 'wornways', (string) json_encode(['from' => 'activities/2026/ride.fit', 'to' => 'wornways/inputs/ride.fit']))->getStatusCode());
    }

    public function testNoTokenAndBadPaths(): void
    {
        $this->client->request('GET', '/files/owner-notes/a.txt');
        self::assertSame(401, $this->client->getResponse()->getStatusCode());
        self::assertSame('Bearer', $this->client->getResponse()->headers->get('WWW-Authenticate'));
        $this->client->request('GET', '/files/owner-notes/a.txt', [], [], ['HTTP_AUTHORIZATION' => 'Bearer owner.forged']);
        self::assertSame(401, $this->client->getResponse()->getStatusCode());

        self::assertSame(400, $this->send('PUT', '/files/onlyafolder', 'owner', 'x')->getStatusCode());
        self::assertSame(400, $this->send('PUT', '/files/a//b', 'owner', 'x')->getStatusCode());
        self::assertSame(400, $this->send('POST', '/move', 'owner', '{"from": "a/b"}')->getStatusCode());
    }

    public function testTheSizeLimit(): void
    {
        $refused = $this->send('PUT', '/files/owner-notes/huge.bin', 'owner', 'x', ['Content-Length' => (string) (6 * 1024 ** 3)]);
        self::assertSame(413, $refused->getStatusCode());
        self::assertSame('too_large', $this->json($refused)['error']);
    }

    /**
     * @param list<array<string, mixed>> $items
     * @return list<array{0: string, 1: string}>
     */
    private static function entries(array $items): array
    {
        return array_map(static fn (array $item): array => [(string) $item['type'], (string) $item['path']], $items);
    }

    /** @return list<string> event types in the outbox for one file, oldest first (its search documents left out) */
    private function events(string $id): array
    {
        return array_values(array_filter(
            $this->allEvents($id),
            static fn (string $type): bool => !str_starts_with($type, 'files.searchDocument.'),
        ));
    }

    /** @return list<string> every event type in the outbox for one file, oldest first */
    private function allEvents(string $id): array
    {
        return array_map('strval', $this->db->fetchFirstColumn("SELECT body::jsonb->>'type' FROM messenger_messages WHERE queue_name = 'outbox' AND body::jsonb->>'subject' = ? ORDER BY id", [$id]));
    }

    /** @return array<string, mixed> the data of the last search document event for one file */
    private function lastSearchDocument(string $id): array
    {
        $body = $this->db->fetchOne("SELECT body FROM messenger_messages WHERE queue_name = 'outbox' AND body::jsonb->>'subject' = ? AND body::jsonb->>'type' LIKE 'files.searchDocument.%' ORDER BY id DESC LIMIT 1", [$id]);
        $event = json_decode((string) $body, true);

        return is_array($event) && is_array($event['data'] ?? null) ? $event['data'] : [];
    }
}
