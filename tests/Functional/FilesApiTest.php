<?php

declare(strict_types=1);

namespace Ocs\Tests\Functional;

use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Upload, listing, metadata, download and delete of files and collections.
 */
final class FilesApiTest extends ApiTestCase
{
    private static string $collectionId;
    /** @var array{collection_id: string, id: string, name: string} */
    private static array $textFile;
    private static string $textContent;
    /** @var array{collection_id: string, id: string, name: string} */
    private static array $pngFile;
    /** @var array{collection_id: string, id: string, name: string} */
    private static array $wavFile;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        $text = self::textFixture();
        self::$textContent = (string)file_get_contents($text);
        self::$textFile = self::uploadIntoNewCollection($text, ['title' => 'Test txt', 'tags' => 'a,b']);
        self::$collectionId = self::$textFile['collection_id'];
        self::$pngFile = self::uploadIntoCollection(self::pngFixture(), self::$collectionId);
        self::$wavFile = self::uploadIntoCollection(self::wavFixture(), self::$collectionId);
    }

    public function testHealth(): void
    {
        self::assertStatus(200, self::get('/index/health'));
    }

    public function testUploadsLandInOneCollection(): void
    {
        self::assertSame(self::$collectionId, self::$pngFile['collection_id']);
        self::assertSame(self::$collectionId, self::$wavFile['collection_id']);
    }

    public function testWavIsDetectedAsAudio(): void
    {
        $response = self::get('/files/file', ['id' => self::$wavFile['id']]);

        self::assertStatus(200, $response);
        self::assertSame('audio/x-wav', $response->json('file.type'));
    }

    public function testFilesIndexListsTheOwnersFiles(): void
    {
        $response = self::get('/files/index', ['client_id' => self::$clientId, 'owner_id' => self::$ownerId]);

        self::assertStatus(200, $response);
        self::assertCount(3, $response->json('files'));
    }

    public function testFilesIndexSearchSortAndPaging(): void
    {
        $response = self::get('/files/index', [
            'client_id' => self::$clientId,
            'collection_id' => self::$collectionId,
            'search' => 'Test',
            'sort' => 'name',
            'perpage' => '2',
            'page' => '1',
        ]);

        self::assertStatus(200, $response);
        self::assertLessThanOrEqual(2, count($response->json('files') ?? []));
    }

    public function testFileAsJson(): void
    {
        $response = self::get('/files/file', ['id' => self::$textFile['id']]);

        self::assertStatus(200, $response);
        self::assertSame('Test txt', $response->json('file.title'));
    }

    public function testFileAsXml(): void
    {
        $response = self::get('/files/file', ['id' => self::$textFile['id'], 'format' => 'xml']);

        self::assertStatus(200, $response);
        self::assertNotFalse(simplexml_load_string($response->body), 'Response is not XML');
    }

    public function testCollectionsIndex(): void
    {
        $response = self::get('/collections/index', ['client_id' => self::$clientId, 'owner_id' => self::$ownerId]);

        self::assertStatus(200, $response);
    }

    public function testCollectionListsItsFiles(): void
    {
        $response = self::get('/collections/collection', ['id' => self::$collectionId]);

        self::assertStatus(200, $response);
        self::assertSame(3, (int)$response->json('collection.files'), 'collection.files is the number of files');
    }

    public function testMediaIndexAndOwners(): void
    {
        self::assertStatus(200, self::get('/media/index', ['client_id' => self::$clientId, 'owner_id' => self::$ownerId]));
        self::assertStatus(200, self::get('/media/owners', ['client_id' => self::$clientId]));
    }

    public function testUpdateMetadataWithoutFile(): void
    {
        $response = self::upload(null, ['id' => self::$textFile['id']], [
            'method' => 'put',
            'title' => 'Renamed',
            'description' => 'desc äöü',
        ]);
        self::assertStatus(200, $response);

        $file = self::get('/files/file', ['id' => self::$textFile['id']]);
        self::assertSame('Renamed', $file->json('file.title'));
        self::assertSame('desc äöü', $file->json('file.description'));
    }

    public function testAdminPutFile(): void
    {
        $query = ['client_id' => self::$clientId, 'secret' => self::$secret, 'id' => self::$pngFile['id'], 'format' => 'json'];
        $response = self::request('PUT', self::url('/files/file', $query), ['body' => $query + ['version' => '2.0']]);
        self::assertStatus(200, $response);

        self::assertSame('2.0', self::get('/files/file', ['id' => self::$pngFile['id']])->json('file.version'));
    }

    public function testDownloadWithValidToken(): void
    {
        $response = self::download('valid');

        self::assertStatus(200, $response);
        self::assertSame(self::$textContent, $response->body);
    }

    public function testHeadDownload(): void
    {
        self::assertStatus(200, self::download('valid', 'HEAD'));
    }

    #[DataProvider('downloadTokenModes')]
    public function testDownloadTokenModes(string $mode, int $expectedStatus): void
    {
        self::assertStatus($expectedStatus, self::download($mode));
    }

    /**
     * @return array<string, array{string, int}>
     */
    public static function downloadTokenModes(): array
    {
        return [
            'expired token' => ['expired', 410],
            'wrong download hash' => ['badhash', 400],
            'legacy token without jti, iat and exp' => ['legacy', 200],
        ];
    }

    #[DataProvider('fileNamesWithUmlauts')]
    public function testUploadKeepsUmlautsInTheFileName(string $uploaded, string $stored): void
    {
        $response = self::upload(self::textFixture(), ['owner_id' => self::$ownerId], [], $uploaded);

        self::assertStatus(200, $response);
        self::assertSame($stored, $response->json('file.name'));
    }

    /**
     * mb_detect_encoding() takes the first two for JIS since PHP 8, with the application's
     * detect order.
     *
     * @return array<string, array{string, string}>
     */
    public static function fileNamesWithUmlauts(): array
    {
        return [
            'Bericht für März' => ['Bericht für März.txt', 'Bericht-für-März.txt'],
            'Präsentation final' => ['Präsentation final.txt', 'Präsentation-final.txt'],
            'Präsentation über Straße' => ['Präsentation über Straße.txt', 'Präsentation-über-Straße.txt'],
        ];
    }

    public function testUploadShortensLongFileNamesToWholeCharacters(): void
    {
        $response = self::upload(self::textFixture(), ['owner_id' => self::$ownerId], [], str_repeat('ä', 200) . '.txt');

        self::assertStatus(200, $response);
        $name = (string)$response->json('file.name');
        self::assertLessThanOrEqual(255, strlen($name));
        self::assertTrue(mb_check_encoding($name, 'UTF-8'), 'Name was cut inside a character');
        self::assertSame(str_repeat('ä', 125) . '.txt', $name);
    }

    public function testZsyncKeepsTheFileName(): void
    {
        // The upload filter turns the space into "-" and keeps umlauts and "%".
        $response = self::upload(self::textFixture(), ['owner_id' => self::$ownerId], [], 'zsync test ä%.txt');
        self::assertStatus(200, $response);
        $name = (string)$response->json('file.name');
        self::assertSame('zsync-test-ä%.txt', $name);

        $token = self::downloadToken((string)$response->json('file.collection_id'), (string)$response->json('file.id'));
        $zsync = self::request('GET', self::url('/files/download/j/' . $token . '/' . rawurlencode($name) . '.zsync'));

        self::assertStatus(200, $zsync);
        self::assertStringStartsWith('zsync: ', $zsync->body);
        self::assertStringContainsString("\nURL: $name\n", $zsync->body);
    }

    public function testDeleteFileNeedsTheSecret(): void
    {
        $response = self::adminRequest('DELETE', '/files/file', ['id' => self::$wavFile['id']], 'wrong');

        self::assertStatus(403, $response);
    }

    public function testDeleteFile(): void
    {
        $file = self::uploadIntoNewCollection(self::textFixture());

        self::assertStatus(200, self::adminRequest('DELETE', '/files/file', ['id' => $file['id']]));
    }

    public function testDeleteCollection(): void
    {
        $file = self::uploadIntoNewCollection(self::textFixture());

        $response = self::adminRequest('DELETE', '/collections/collection', ['id' => $file['collection_id']]);

        self::assertStatus(200, $response);
    }

    private static function download(string $mode, string $method = 'GET'): ApiResponse
    {
        $token = self::downloadToken(self::$collectionId, self::$textFile['id'], $mode);
        $url = self::url('/files/download/j/' . $token . '/' . rawurlencode(self::$textFile['name']), ['format' => 'json']);

        return self::request($method, $url);
    }
}
