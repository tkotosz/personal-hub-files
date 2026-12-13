<?php

declare(strict_types=1);

namespace App\Tests\GraphQL;

use App\Access\Caller;
use App\Files\Files;
use App\Files\Path;
use App\GraphQL\FileSchema;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** The admin subgraph against the real database, in a transaction that is rolled back. */
final class FileSchemaTest extends KernelTestCase
{
    private Connection $db;
    private FileSchema $schema;
    private Files $files;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = self::getContainer()->get(Connection::class);
        $this->schema = self::getContainer()->get(FileSchema::class);
        $this->files = self::getContainer()->get(Files::class);
        $this->db->beginTransaction();
    }

    protected function tearDown(): void
    {
        $this->db->rollBack();
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $variables
     * @return array<string, mixed>
     */
    private function query(?Caller $caller, string $query, array $variables = []): array
    {
        return $this->schema->admin($caller)->execute($query, $variables);
    }

    private function put(Caller $caller, string $path, string $content): string
    {
        $local = (string) tempnam(sys_get_temp_dir(), 'test');
        file_put_contents($local, $content);
        $file = $this->files->put($caller, Path::parseFile($path) ?? throw new \LogicException($path), $local, hash('sha256', $content), strlen($content), 'text/plain', false);
        unlink($local);

        return (string) $file['file']['id'];
    }

    public function testTheOwnerListsEveryFolder(): void
    {
        $this->put(Caller::owner(), 'zz-test-a/one.txt', 'one');
        $this->put(Caller::service('wornways'), 'wornways/zz-test/two.txt', 'two!');
        $result = $this->query(Caller::owner(), '{ files(prefix: "zz-test-a/") { totalCount nodes { path name folder size mediaType } } folders { name fileCount size } }');
        self::assertSame([['path' => 'zz-test-a/one.txt', 'name' => 'one.txt', 'folder' => 'zz-test-a', 'size' => 3.0, 'mediaType' => 'text/plain']], $result['data']['files']['nodes']);
        $folders = array_column($result['data']['folders'], null, 'name');
        self::assertSame(1, $folders['zz-test-a']['fileCount']);
        self::assertArrayHasKey('wornways', $folders);
    }

    public function testAServiceSeesItsOwnAndGrantedFoldersOnly(): void
    {
        $this->put(Caller::owner(), 'secret-stuff/a.txt', 'a');
        $id = $this->put(Caller::service('activities'), 'activities/ride.fit', 'fit');
        $wornways = Caller::service('wornways');
        $folders = array_column($this->query($wornways, '{ folders { name } }')['data']['folders'], 'name');
        self::assertContains('activities', $folders);
        self::assertNotContains('secret-stuff', $folders);
        self::assertSame('activities/ride.fit', $this->query($wornways, 'query($id: ID!) { file(id: $id) { path } }', ['id' => $id])['data']['file']['path']);
        self::assertNull($this->query(Caller::service('stranger'), 'query($id: ID!) { file(id: $id) { path } }', ['id' => $id])['data']['file']);
        self::assertSame('No access to the folder "secret-stuff".', $this->query($wornways, '{ files(folder: "secret-stuff") { totalCount } }')['errors'][0]['message']);
    }

    public function testDeleteAndRestore(): void
    {
        $id = $this->put(Caller::owner(), 'zz-test-b/note.txt', 'note');
        $deleted = $this->query(Caller::owner(), 'mutation($id: ID!) { deleteFile(id: $id) { file { deletedAt } userErrors { code } } }', ['id' => $id]);
        self::assertNotNull($deleted['data']['deleteFile']['file']['deletedAt']);
        self::assertSame(1, $this->query(Caller::owner(), '{ deletedFiles { totalCount } }')['data']['deletedFiles']['totalCount'] >= 1 ? 1 : 0);

        // Someone else took the path meanwhile: the restore is refused.
        $this->put(Caller::owner(), 'zz-test-b/note.txt', 'newer');
        $refused = $this->query(Caller::owner(), 'mutation($id: ID!) { restoreFile(id: $id) { file { id } userErrors { code } } }', ['id' => $id]);
        self::assertSame([['code' => 'CONFLICT']], $refused['data']['restoreFile']['userErrors']);

        $this->db->executeStatement("UPDATE files SET path = 'zz-test-b/note-old.txt' WHERE id = ?", [$id]);
        $restored = $this->query(Caller::owner(), 'mutation($id: ID!) { restoreFile(id: $id) { file { deletedAt } userErrors { code } } }', ['id' => $id]);
        self::assertSame([], $restored['data']['restoreFile']['userErrors']);
        self::assertNull($restored['data']['restoreFile']['file']['deletedAt']);

        $wrong = $this->query(Caller::service('wornways'), 'mutation($id: ID!) { deleteFile(id: $id) { userErrors { code } } }', ['id' => $id]);
        self::assertSame([['code' => 'FORBIDDEN']], $wrong['data']['deleteFile']['userErrors']);
    }

    public function testFederationWithoutATokenGivesOnlyTheSchema(): void
    {
        $sdl = $this->query(null, '{ _service { sdl } }')['data']['_service']['sdl'];
        self::assertStringContainsString('type File @key(fields: "id")', $sdl);
        self::assertSame('Unauthenticated: no valid identity token.', $this->query(null, '{ folders { name } }')['errors'][0]['message']);
    }

    public function testAFileAsAnEntityForOtherServicesTypes(): void
    {
        $id = $this->put(Caller::service('wornways'), 'wornways/videos/v.mp4', 'video');
        $query = 'query($r: [_Any!]!) { _entities(representations: $r) { ... on File { path size } } }';
        $result = $this->query(Caller::owner(), $query, ['r' => [['__typename' => 'File', 'id' => $id]]]);
        self::assertSame([['path' => 'wornways/videos/v.mp4', 'size' => 5.0]], $result['data']['_entities']);
    }

    public function testTheDriveConnectionIsTheOwnersOnly(): void
    {
        $status = $this->query(Caller::owner(), '{ drive { storage connected account } }');
        self::assertSame(['storage' => 'local-disk', 'connected' => false, 'account' => null], $status['data']['drive']);
        self::assertSame('Only the owner sees the Drive connection.', $this->query(Caller::service('wornways'), '{ drive { connected } }')['errors'][0]['message']);
        $refused = $this->query(Caller::service('wornways'), 'mutation { connectGoogleDrive(code: "c", redirectUri: "r", codeVerifier: "v") { userErrors { code } } }');
        self::assertSame([['code' => 'FORBIDDEN']], $refused['data']['connectGoogleDrive']['userErrors']);
    }

    public function testOnTheLocalDiskThereIsNoDriveToAddFromAndNoPicker(): void
    {
        $result = $this->query(Caller::owner(), 'mutation { addFromDrive(driveFileIds: ["abc"], directory: "owner-notes") { added { files { id } userErrors { code message } } userErrors { code } } }');
        self::assertSame('NOT_SUPPORTED', $result['data']['addFromDrive']['added'][0]['userErrors'][0]['code']);
        self::assertNull($this->query(Caller::owner(), '{ drivePicker { accessToken } }')['data']['drivePicker']);
        $denied = $this->query(Caller::service('wornways'), 'mutation { addFromDrive(driveFileIds: ["abc"], directory: "wornways") { added { driveFileId } userErrors { code } } }');
        self::assertSame('FORBIDDEN', $denied['data']['addFromDrive']['userErrors'][0]['code']);
    }

    public function testDeletingADirectoryOnTheLocalDisk(): void
    {
        $id = $this->put(Caller::owner(), 'zz-dir/sub/one.txt', 'one');
        $result = $this->query(Caller::owner(), 'mutation { deleteDirectory(path: "zz-dir/sub") { path userErrors { code } } }');
        self::assertSame(['path' => 'zz-dir/sub', 'userErrors' => []], $result['data']['deleteDirectory']);
        self::assertNotNull($this->db->fetchOne('SELECT deleted_at FROM files WHERE id = ?', [$id]));
        $missing = $this->query(Caller::owner(), 'mutation { deleteDirectory(path: "zz-dir/sub") { path userErrors { code } } }');
        self::assertSame('NOT_FOUND', $missing['data']['deleteDirectory']['userErrors'][0]['code']);
    }
}
