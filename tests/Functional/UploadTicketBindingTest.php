<?php

declare(strict_types=1);

namespace Ocs\Tests\Functional;

use CURLFile;

/**
 * Upload tickets sign only the URL, so the form fields must match the signed query
 * (Files::bindSignedParams).
 */
final class UploadTicketBindingTest extends ApiTestCase
{
    private static string $collectionId;
    private static string $fileId;
    private static string $file;

    public static function setUpBeforeClass(): void
    {
        parent::setUpBeforeClass();

        self::$file = self::textFixture();
        $uploaded = self::uploadIntoNewCollection(self::$file);
        self::$collectionId = $uploaded['collection_id'];
        self::$fileId = $uploaded['id'];
    }

    public static function tearDownAfterClass(): void
    {
        // Only has data if a test that expects a rejection failed.
        if (isset(self::$ownerId)) {
            self::adminRequest('DELETE', '/owners/owner', ['id' => self::otherOwnerId()]);
        }
        parent::tearDownAfterClass();
    }

    public function testUploadIntoSignedCollection(): void
    {
        $response = self::upload(self::$file, ['owner_id' => self::$ownerId, 'collection_id' => self::$collectionId]);

        self::assertStatus(200, $response);
        self::assertSame(self::$collectionId, (string)$response->json('file.collection_id'));
    }

    public function testOwnerIdInFormMustMatchTheSignedOne(): void
    {
        $response = self::send(['owner_id' => self::$ownerId], ['owner_id' => self::otherOwnerId()]);

        self::assertStatus(403, $response);
    }

    public function testOwnerIdMustBeSigned(): void
    {
        $response = self::send([], ['owner_id' => self::$ownerId]);

        self::assertStatus(403, $response);
    }

    public function testCollectionIdOnlyInFormIsRejected(): void
    {
        $response = self::send(
            ['owner_id' => self::$ownerId],
            ['owner_id' => self::$ownerId, 'collection_id' => self::$collectionId]
        );

        self::assertStatus(403, $response);
    }

    public function testLocalFilePathIsRejected(): void
    {
        $response = self::send(
            ['owner_id' => self::$ownerId],
            ['owner_id' => self::$ownerId, 'local_file_path' => '/etc/hostname']
        );

        self::assertStatus(403, $response);
    }

    public function testDownloadedCountIsRejected(): void
    {
        $response = self::send(
            ['owner_id' => self::$ownerId],
            ['owner_id' => self::$ownerId, 'downloaded_count' => '5']
        );

        self::assertStatus(403, $response);
    }

    public function testTamperedQueryIsRejected(): void
    {
        $url = self::signedUrl('/files/upload', ['client_id' => self::$clientId, 'owner_id' => self::$ownerId]);
        $url = str_replace('owner_id=' . self::$ownerId, 'owner_id=' . self::otherOwnerId(), $url);

        $response = self::post($url, ['owner_id' => self::otherOwnerId()]);

        self::assertStatus(403, $response);
    }

    public function testUnsignedUploadIsRejected(): void
    {
        $url = self::url('/files/upload', ['client_id' => self::$clientId, 'owner_id' => self::$ownerId]);

        $response = self::post($url, ['owner_id' => self::$ownerId]);

        self::assertStatus(403, $response);
    }

    public function testReplaceSignedFile(): void
    {
        $response = self::send(['id' => self::$fileId], ['id' => self::$fileId, 'method' => 'put']);

        self::assertStatus(200, $response);
    }

    public function testReplaceWithOtherIdInFormIsRejected(): void
    {
        $response = self::send(['id' => self::$fileId], ['id' => '999999999', 'method' => 'put']);

        self::assertStatus(403, $response);
    }

    public function testReplaceNeedsTheSignedId(): void
    {
        $response = self::send([], ['id' => self::$fileId, 'method' => 'put']);

        self::assertStatus(403, $response);
    }

    /**
     * Upload whose form differs from the signed query.
     *
     * @param array<string, string> $signed signed besides client_id
     * @param array<string, string> $form   sent in the form besides client_id
     */
    private static function send(array $signed, array $form): ApiResponse
    {
        return self::post(self::signedUrl('/files/upload', ['client_id' => self::$clientId] + $signed), $form);
    }

    /**
     * @param array<string, string> $form sent besides client_id, format and the file
     */
    private static function post(string $url, array $form): ApiResponse
    {
        $form = ['client_id' => self::$clientId] + $form + ['format' => 'json', 'file' => new CURLFile(self::$file)];

        return self::request('POST', $url, ['form' => $form]);
    }

    private static function otherOwnerId(): string
    {
        return (string)((int)self::$ownerId + 1);
    }
}
