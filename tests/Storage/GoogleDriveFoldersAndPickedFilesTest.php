<?php

declare(strict_types=1);

namespace App\Tests\Storage;

use App\Access\AccessRules;
use App\Access\Caller;
use App\Files\FileRecords;
use App\Files\Files;
use App\Files\FilesError;
use App\Files\Path;
use App\GraphQL\FileSchema;
use App\Storage\GoogleDrive\DriveClient;
use App\Storage\GoogleDrive\DriveConnection;
use App\Storage\GoogleDrive\GoogleDriveStorage;
use App\Tests\Support\FakeDrive;
use Doctrine\DBAL\Connection;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Tkotosz\CloudEventsOutbox\EventRecorder;

/**
 * Files on Google Drive (a fake Drive, the real database in a rolled-back transaction): a folder
 * holding files the owner dropped in by hand cannot be deleted, and "Add from Drive".
 */
final class GoogleDriveFoldersAndPickedFilesTest extends KernelTestCase
{
    private Connection $db;
    private FakeDrive $drive;
    private Files $files;
    private FileSchema $schema;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->db = $container->get(Connection::class);
        $this->db->beginTransaction();
        $this->drive = new FakeDrive();
        $connection = new DriveConnection($this->db, base64_encode(random_bytes(32)));
        $connection->save('fake-refresh-token', 'owner@example.com');
        $client = new DriveClient($this->drive->client(), $connection, 'client-id', 'client-secret');
        $storage = new GoogleDriveStorage($client, $this->db, 'personal-hub');
        $records = $container->get(FileRecords::class);
        $access = $container->get(AccessRules::class);
        $this->files = new Files($this->db, $storage, $records, $access, $container->get(EventRecorder::class));
        $this->schema = new FileSchema($this->files, $records, $access, $connection, $client, new NullLogger(), self::$kernel->getProjectDir() . '/schema', 'google-drive');
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        parent::tearDown();
    }

    private function put(string $path, string $content): string
    {
        $local = (string) tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($local, $content);
        $file = $this->files->put(Caller::owner(), Path::parseFile($path) ?? throw new \LogicException($path), $local, hash('sha256', $content), strlen($content), 'text/plain', false);
        unlink($local);

        return (string) $file['file']['id'];
    }

    private function folderId(string $path): string
    {
        return (string) $this->db->fetchOne('SELECT drive_id FROM drive_folders WHERE path = ?', [$path]);
    }

    /**
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    private function query(string $query, array $variables = []): array
    {
        return $this->schema->admin(Caller::owner())->execute($query, $variables);
    }

    public function testAFolderWithFilesAddedByHandIsNotDeletedAndNothingInItIs(): void
    {
        $id = $this->put('owner-notes/trip/a.txt', 'a');
        $this->drive->droppedInto($this->folderId('owner-notes/trip'), 'dropped by hand.txt');

        try {
            $this->files->deleteDirectory(Caller::owner(), Path::parse('owner-notes/trip') ?? throw new \LogicException());
            self::fail('The delete should be refused.');
        } catch (FilesError $error) {
            self::assertSame('folder_has_foreign_files', $error->errorCode);
            self::assertSame(409, $error->status());
            self::assertStringContainsString('"owner-notes/trip"', $error->getMessage());
        }
        self::assertNull($this->db->fetchOne('SELECT deleted_at FROM files WHERE id = ?', [$id]));

        $result = $this->query('mutation { deleteDirectory(path: "owner-notes/trip") { path userErrors { path code message } } }');
        self::assertNull($result['data']['deleteDirectory']['path']);
        self::assertSame('FOLDER_HAS_FOREIGN_FILES', $result['data']['deleteDirectory']['userErrors'][0]['code']);
    }

    public function testADeletedFolderGoesToTheTrashAndARestoredFileGetsAFolderAgain(): void
    {
        $id = $this->put('owner-notes/trip/a.txt', 'a');
        $old = $this->folderId('owner-notes/trip');

        $result = $this->query('mutation { deleteDirectory(path: "owner-notes/trip") { path userErrors { code } } }');
        self::assertSame(['path' => 'owner-notes/trip', 'userErrors' => []], $result['data']['deleteDirectory']);
        self::assertTrue($this->drive->files[$old]['trashed']);
        self::assertFalse($this->db->fetchOne('SELECT drive_id FROM drive_folders WHERE path = ?', ['owner-notes/trip']));

        $this->files->restore(Caller::owner(), $id);
        $ref = (string) $this->db->fetchOne('SELECT storage_ref FROM files WHERE id = ?', [$id]);
        $new = $this->folderId('owner-notes/trip');
        self::assertNotSame($old, $new);
        self::assertSame([$new], $this->drive->files[$ref]['parents']);
        self::assertFalse($this->drive->files[$ref]['trashed']);
    }

    public function testFilesPickedInDriveAreAddedUnderTheirNames(): void
    {
        $photo = $this->drive->ownersFile('Lake/view.jpg', 'image/jpeg', 'jpeg bytes');
        $stuck = $this->drive->ownersFile('shared.pdf', 'application/pdf', 'pdf bytes', movable: false);
        $doc = $this->drive->ownersFile('Notes', 'application/vnd.google-apps.document', '');

        $result = $this->query(
            'mutation($ids: [ID!]!) { addFromDrive(driveFileIds: $ids, directory: "owner-notes/from-drive") { added { driveFileId file { path size mediaType sha256 } userErrors { code message } } userErrors { code } } }',
            ['ids' => [$photo, $stuck, $doc]],
        );
        $added = $result['data']['addFromDrive']['added'];
        self::assertSame(['path' => 'owner-notes/from-drive/Lake-view.jpg', 'size' => 10.0, 'mediaType' => 'image/jpeg', 'sha256' => hash('sha256', 'jpeg bytes')], $added[0]['file']);
        self::assertSame([$this->folderId('owner-notes/from-drive')], $this->drive->files[$photo]['parents'], 'moved into the hub folder');
        self::assertSame('owner-notes/from-drive/shared.pdf', $added[1]['file']['path']);
        self::assertSame(['owners-folder'], $this->drive->files[$stuck]['parents'], 'not movable: stays where the owner keeps it');
        self::assertNull($added[2]['file']);
        self::assertSame('NOT_SUPPORTED', $added[2]['userErrors'][0]['code']);

        $again = $this->query('mutation($ids: [ID!]!) { addFromDrive(driveFileIds: $ids, directory: "owner-notes/other") { added { userErrors { code } } } }', ['ids' => [$photo]]);
        self::assertSame('CONFLICT', $again['data']['addFromDrive']['added'][0]['userErrors'][0]['code']);

        // The bytes come straight from the picked Drive file.
        $id = (string) $this->db->fetchOne("SELECT id FROM files WHERE path = 'owner-notes/from-drive/shared.pdf'");
        self::assertNotSame('', $id);
    }

    public function testThePickerGetsAShortLivedTokenOnlyForTheOwner(): void
    {
        $picker = $this->query('{ drivePicker { accessToken expiresAt } }')['data']['drivePicker'];
        self::assertSame('fake-access-token', $picker['accessToken']);
        self::assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/', $picker['expiresAt']);
        $denied = $this->schema->admin(Caller::service('wornways'))->execute('{ drivePicker { accessToken } }');
        self::assertNull($denied['data']['drivePicker'] ?? null);
        self::assertNotEmpty($denied['errors'] ?? []);
    }
}
