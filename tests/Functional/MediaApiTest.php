<?php

declare(strict_types=1);

namespace Ocs\Tests\Functional;

use CURLFile;

/**
 * Media index, streaming, thumbnails and waveform of an uploaded audio file.
 */
final class MediaApiTest extends ApiTestCase
{
    private static string $wav;
    private static string $genre;
    private static string $collectionId;
    private static string $fileId;
    private static string $mediaId;
    private static string $albumId;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$genre = 'phpunit genre ' . bin2hex(random_bytes(4));
        self::$wav = self::wavFixture(16000, ['genre' => self::$genre]);
        $uploaded = self::uploadIntoNewCollection(self::$wav);
        self::$collectionId = $uploaded['collection_id'];
        self::$fileId = $uploaded['id'];

        $index = self::get('/media/index', ['client_id' => self::$clientId, 'collection_id' => self::$collectionId]);
        self::assertStatus(200, $index);
        $media = array_values($index->json('index') ?? [])[0] ?? [];
        self::assertNotEmpty($media['id'] ?? null, 'No media entry for the uploaded wav: ' . $index->describe());
        self::$mediaId = (string)$media['id'];
        self::$albumId = (string)$media['album_id'];
    }

    public function testMedia(): void
    {
        $response = self::get('/media/media', ['id' => self::$mediaId]);

        self::assertStatus(200, $response);
    }

    public function testStreamReturnsTheWholeFile(): void
    {
        $response = self::request('GET', self::url('/media/stream', ['id' => self::$mediaId]));

        self::assertStatus(200, $response);
        self::assertSame(filesize(self::$wav), strlen($response->body));
    }

    public function testHeadStream(): void
    {
        self::assertStatus(200, self::request('HEAD', self::url('/media/stream', ['id' => self::$mediaId])));
    }

    public function testOwnersAndCollections(): void
    {
        $query = ['client_id' => self::$clientId, 'owner_id' => self::$ownerId];

        self::assertStatus(200, self::get('/media/owners', $query));
        self::assertStatus(200, self::get('/media/collections', $query));
    }

    public function testGenresListTheGenreTag(): void
    {
        $response = self::get('/media/genres', ['client_id' => self::$clientId, 'owner_id' => self::$ownerId]);

        self::assertStatus(200, $response);
        self::assertStringContainsString(self::$genre, $response->body);
    }

    public function testGenresIsNotFoundForAnUnusedGenre(): void
    {
        $response = self::get('/media/genres', [
            'client_id' => self::$clientId,
            'owner_id' => self::$ownerId,
            'genre' => self::$genre . ' unused',
        ]);

        self::assertStatus(404, $response);
    }

    public function testCollectionThumbnail(): void
    {
        $response = self::adminPost('/media/collectionthumbnail', [
            'id' => self::$collectionId,
            'file' => new CURLFile(self::pngFixture(120, 160)),
        ]);
        self::assertStatus(200, $response);

        $thumbnail = self::request('GET', self::url('/media/collectionthumbnail', ['id' => self::$collectionId]));
        self::assertStatus(200, $thumbnail);
        self::assertSame('image/jpeg', $thumbnail->contentType());
    }

    public function testAlbumThumbnail(): void
    {
        $response = self::adminPost('/media/albumthumbnail', [
            'id' => self::$albumId,
            'file' => new CURLFile(self::pngFixture(120, 160, 80)),
        ]);
        self::assertStatus(200, $response);

        $thumbnail = self::request('GET', self::url('/media/albumthumbnail', ['id' => self::$albumId]));
        self::assertStatus(200, $thumbnail);
        self::assertSame('image/jpeg', $thumbnail->contentType());
    }

    public function testWaveform(): void
    {
        $response = self::get('/waveform/file', ['id' => self::$fileId]);

        self::assertStatus(200, $response);
    }
}
