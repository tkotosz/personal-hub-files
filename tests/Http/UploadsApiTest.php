<?php

declare(strict_types=1);

namespace App\Tests\Http;

use App\Files\FilesError;
use App\Uploads\UploadGrantPurger;
use App\Uploads\UploadGrants;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\HttpFoundation\Response;

/**
 * One-use uploads into inbox/ (contract/files.md in personal-hub, "Uploads"): the URL's token is
 * the only credential. The local-disk storage and the real database, in a transaction that is
 * rolled back. The test environment's upload limit is 1024 bytes (phpunit.dist.xml).
 */
final class UploadsApiTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $db;
    private UploadGrants $grants;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        $this->grants = self::getContainer()->get(UploadGrants::class);
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        parent::tearDown();
    }

    /** `$contentType` '' sends none (the test client would send a form's otherwise), as `curl -T` does. */
    private function upload(string $token, string $body, string $contentType = ''): Response
    {
        $server = ['CONTENT_TYPE' => $contentType];
        $this->client->request('PUT', '/uploads/' . $token, [], [], $server, $body);

        return $this->client->getResponse();
    }

    /** @return array<string, mixed> */
    private function json(Response $response): array
    {
        $data = json_decode((string) $response->getContent(), true);
        self::assertIsArray($data, (string) $response->getContent());

        return $data;
    }

    private function fileAt(string $path): ?string
    {
        $content = $this->db->fetchOne('SELECT media_type FROM files WHERE path = ? AND deleted_at IS NULL', [$path]);

        return $content === false ? null : (string) $content;
    }

    public function testAnUploadLandsInTheInboxOnceWithoutAnyOtherCredential(): void
    {
        $grant = $this->grants->create('zz-invoice.pdf', null);
        self::assertSame('inbox/zz-invoice.pdf', $grant['path']);

        $created = $this->upload($grant['token'], '%PDF-1.7 hello', 'application/pdf');
        self::assertSame(201, $created->getStatusCode(), (string) $created->getContent());
        $file = $this->json($created);
        self::assertSame('inbox/zz-invoice.pdf', $file['path']);
        self::assertSame('application/pdf', $file['mediaType']);
        self::assertSame(hash('sha256', '%PDF-1.7 hello'), $file['sha256']);
        self::assertSame(['files.file.created'], $this->db->fetchFirstColumn("SELECT body::jsonb->>'type' FROM messenger_messages WHERE queue_name = 'outbox' AND body::jsonb->>'subject' = ? AND body::jsonb->>'type' LIKE 'files.file.%'", [$file['id']]));
        self::assertSame($file['id'], $this->db->fetchOne('SELECT file_id FROM upload_grants WHERE path = ?', ['inbox/zz-invoice.pdf']));

        $again = $this->upload($grant['token'], 'something else', 'text/plain');
        self::assertSame(401, $again->getStatusCode());
        self::assertSame('unauthenticated', $this->json($again)['error']);
    }

    public function testUnknownAndExpiredTokensAreRefused(): void
    {
        self::assertSame(401, $this->upload('not-a-token', 'x')->getStatusCode());

        $grant = $this->grants->create('zz-late.txt', null);
        $this->db->executeStatement("UPDATE upload_grants SET expires_at = now() - interval '1 second' WHERE path = 'inbox/zz-late.txt'");
        self::assertSame(401, $this->upload($grant['token'], 'too late')->getStatusCode());
        self::assertNull($this->fileAt('inbox/zz-late.txt'));
    }

    public function testTheMediaTypeComesFromTheRequestOrElseTheGrant(): void
    {
        $grant = $this->grants->create('zz-photo.jpg', 'image/jpeg');
        self::assertSame(201, $this->upload($grant['token'], 'jpeg bytes')->getStatusCode());
        self::assertSame('image/jpeg', $this->fileAt('inbox/zz-photo.jpg'));

        // The generic type HTTP clients send for raw bytes says nothing: the URL's type wins.
        $generic = $this->grants->create('zz-scan.pdf', 'application/pdf');
        self::assertSame(201, $this->upload($generic['token'], '%PDF', 'application/octet-stream')->getStatusCode());
        self::assertSame('application/pdf', $this->fileAt('inbox/zz-scan.pdf'));
        // A specific type sent with the upload wins over the URL's.
        $sent = $this->grants->create('zz-sent.png', 'image/jpeg');
        self::assertSame(201, $this->upload($sent['token'], 'png', 'image/png')->getStatusCode());
        self::assertSame('image/png', $this->fileAt('inbox/zz-sent.png'));

        $plain = $this->grants->create('zz-blob', null);
        self::assertSame(201, $this->upload($plain['token'], 'bytes')->getStatusCode());
        self::assertSame('application/octet-stream', $this->fileAt('inbox/zz-blob'));
    }

    public function testATakenNameGetsANumberAndAnOpenGrantHoldsItsName(): void
    {
        $first = $this->grants->create('zz-scan.pdf', null);
        // The first grant is still open: its path is held.
        self::assertSame('inbox/zz-scan (2).pdf', $this->grants->create('zz-scan.pdf', null)['path']);
        self::assertSame(201, $this->upload($first['token'], 'one')->getStatusCode());
        self::assertSame('inbox/zz-scan (3).pdf', $this->grants->create('zz-scan.pdf', null)['path']);
        // No extension, and a leading dot is part of the name.
        $this->grants->create('zz-README', null);
        self::assertSame('inbox/zz-README (2)', $this->grants->create('zz-README', null)['path']);
        $this->grants->create('.zz-hidden', null);
        self::assertSame('inbox/.zz-hidden (2)', $this->grants->create('.zz-hidden', null)['path']);
    }

    public function testAPathTakenAfterTheUrlWasMadeIsAConflictAndNothingIsReplaced(): void
    {
        $grant = $this->grants->create('zz-race.txt', null);
        // Something else puts a file there in the meantime (a move by the owner, for example).
        $this->db->executeStatement("UPDATE upload_grants SET path = 'inbox/zz-race-other.txt' WHERE path = 'inbox/zz-race.txt'");
        $other = $this->grants->create('zz-race.txt', null);
        self::assertSame(201, $this->upload($other['token'], 'first')->getStatusCode());
        $this->db->executeStatement("UPDATE upload_grants SET path = 'inbox/zz-race.txt' WHERE path = 'inbox/zz-race-other.txt'");

        $conflict = $this->upload($grant['token'], 'second');
        self::assertSame(409, $conflict->getStatusCode(), (string) $conflict->getContent());
        self::assertSame('conflict', $this->json($conflict)['error']);
        self::assertSame(hash('sha256', 'first'), $this->db->fetchOne("SELECT sha256 FROM files WHERE path = 'inbox/zz-race.txt' AND deleted_at IS NULL"));
    }

    public function testTheUploadLimit(): void
    {
        $grant = $this->grants->create('zz-big.bin', null);
        $tooLarge = $this->upload($grant['token'], str_repeat('x', 1025));
        self::assertSame(413, $tooLarge->getStatusCode());
        self::assertNull($this->fileAt('inbox/zz-big.bin'));

        $fits = $this->grants->create('zz-fits.bin', null);
        self::assertSame(201, $this->upload($fits['token'], str_repeat('x', 1024))->getStatusCode());
    }

    public function testOnlyOneSegmentIsAName(): void
    {
        foreach (['', '  ', 'a/b.txt', '..', '.', "bad\nname"] as $name) {
            try {
                $this->grants->create($name, null);
                self::fail(sprintf('"%s" was accepted.', $name));
            } catch (FilesError $error) {
                self::assertSame('invalid_path', $error->errorCode);
            }
        }
    }

    public function testThePurgeForgetsGrantsAWeekAfterTheyExpired(): void
    {
        $this->grants->create('zz-old.txt', null);
        $this->grants->create('zz-recent.txt', null);
        $this->grants->create('zz-open.txt', null);
        $this->db->executeStatement("UPDATE upload_grants SET expires_at = now() - interval '8 days' WHERE path = 'inbox/zz-old.txt'");
        $this->db->executeStatement("UPDATE upload_grants SET expires_at = now() - interval '6 days' WHERE path = 'inbox/zz-recent.txt'");
        $purger = self::getContainer()->get(UploadGrantPurger::class);
        // Its own 7 days, whatever the retention cutoff the daily purge passes.
        self::assertSame(1, $purger->purge(new \DateTimeImmutable('-30 days')));
        self::assertSame(['inbox/zz-open.txt', 'inbox/zz-recent.txt'], $this->db->fetchFirstColumn("SELECT path FROM upload_grants WHERE path LIKE 'inbox/zz-%' ORDER BY path"));
    }
}
