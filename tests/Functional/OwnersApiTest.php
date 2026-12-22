<?php

declare(strict_types=1);

namespace Ocs\Tests\Functional;

/**
 * GDPR delete of everything an owner has.
 */
final class OwnersApiTest extends ApiTestCase
{
    public function testDeleteOwnerRemovesItsFiles(): void
    {
        self::uploadIntoNewCollection(self::textFixture());
        $query = ['client_id' => self::$clientId, 'owner_id' => self::$ownerId];
        self::assertStatus(200, self::get('/files/index', $query));

        self::deleteOwner(self::$ownerId);

        self::assertStatus(404, self::get('/files/index', $query));
        self::assertStatus(404, self::get('/collections/index', $query));
    }

    public function testDeleteOwnerNeedsTheSecret(): void
    {
        self::assertStatus(403, self::adminRequest('DELETE', '/owners/owner', ['id' => self::$ownerId], 'wrong'));
    }

    /**
     * Extracted comics and ebooks, zsync files and the album cover lie outside the collection
     * directory.
     */
    public function testDeleteOwnerRemovesFilesDerivedFromItsUploads(): void
    {
        $comicsDir = self::localDataDir('comicsDir');
        $ebooksDir = self::localDataDir('ebooksDir');
        $zsyncDir = self::localDataDir('zsyncDir');
        $thumbnailsDir = self::localDataDir('thumbnailsDir');

        $audio = self::uploadIntoNewCollection(self::wavFixture(8000, ['cover' => self::pngFixture()]));
        $collectionId = $audio['collection_id'];
        $comicId = self::uploadIntoCollection(self::cbzFixture(), $collectionId)['id'];
        $ebookId = self::uploadIntoCollection(self::epubFixture(), $collectionId)['id'];
        self::assertStatus(200, self::get('/comics/extractcomic', ['id' => $comicId]));
        self::assertStatus(200, self::get('/comics/extractebook', ['id' => $ebookId]));
        $token = self::downloadToken($collectionId, $audio['id']);
        $zsync = self::request('GET', self::url('/files/download/j/' . $token . '/' . rawurlencode($audio['name']) . '.zsync'));
        self::assertStatus(200, $zsync);

        $derived = [
            'extracted comics' => $comicsDir . '/' . $collectionId,
            'extracted ebooks' => $ebooksDir . '/' . $collectionId,
            'zsync file' => $zsyncDir . '/' . $audio['id'] . '.zsync',
            'album cover' => $thumbnailsDir . '/album_' . self::albumId($collectionId) . '.jpg',
        ];
        foreach ($derived as $what => $path) {
            self::assertFileExists($path, "$what was not created");
        }

        self::deleteOwner(self::$ownerId);

        foreach ($derived as $what => $path) {
            self::assertFileDoesNotExist($path, "$what is left after the owner delete");
        }
    }

    /**
     * Albums are shared by all owners of a client, so the cover stays while another owner's
     * media uses the album.
     */
    public function testDeleteOwnerKeepsAnAlbumCoverAnotherOwnerUses(): void
    {
        $thumbnailsDir = self::localDataDir('thumbnailsDir');
        $tags = ['artist' => 'phpunit shared ' . self::$ownerId, 'album' => 'phpunit shared ' . self::$ownerId];
        $otherOwnerId = (string)((int)self::$ownerId + 1);
        self::assertStatus(404, self::get('/collections/index', ['client_id' => self::$clientId, 'owner_id' => $otherOwnerId]));

        try {
            $other = self::upload(self::wavFixture(8000, $tags + ['cover' => self::pngFixture()]), ['owner_id' => $otherOwnerId]);
            self::assertStatus(200, $other);
            $own = self::uploadIntoNewCollection(self::wavFixture(8000, $tags));
            $albumId = self::albumId($own['collection_id']);
            self::assertSame($albumId, self::albumId((string)$other->json('file.collection_id')), 'Both files should share the album');
            $cover = $thumbnailsDir . '/album_' . $albumId . '.jpg';
            self::assertFileExists($cover);

            self::deleteOwner(self::$ownerId);
            self::assertFileExists($cover, 'Cover of an album another owner uses was deleted');

            self::deleteOwner($otherOwnerId);
            self::assertFileDoesNotExist($cover, 'Cover of an album nobody uses any more is left');
        } finally {
            self::adminRequest('DELETE', '/owners/owner', ['id' => $otherOwnerId]);
        }
    }

    private static function deleteOwner(string $ownerId): void
    {
        self::assertStatus(200, self::adminRequest('DELETE', '/owners/owner', ['id' => $ownerId]));
    }

    private static function albumId(string $collectionId): string
    {
        $index = self::get('/media/index', ['client_id' => self::$clientId, 'collection_id' => $collectionId]);
        self::assertStatus(200, $index);
        $albumId = array_values($index->json('index') ?? [])[0]['album_id'] ?? null;
        self::assertNotEmpty($albumId, 'No media for collection ' . $collectionId);

        return (string)$albumId;
    }
}
