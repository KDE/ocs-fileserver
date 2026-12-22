<?php

declare(strict_types=1);

namespace Ocs\Tests\Functional;

/**
 * Profile and favorite CRUD.
 */
final class ProfilesFavoritesApiTest extends ApiTestCase
{
    public function testProfileLifecycle(): void
    {
        $created = self::adminPost('/profiles/profile', [
            'owner_id' => self::$ownerId,
            'name' => 'Tester',
            'email' => 't@example.org',
        ]);
        self::assertStatus(200, $created);
        $profileId = (string)$created->json('profile.id');

        self::assertStatus(200, self::get('/profiles/index', ['client_id' => self::$clientId, 'owner_id' => self::$ownerId]));

        $updated = self::request('PUT', self::url('/profiles/profile'), ['body' => [
            'client_id' => self::$clientId,
            'secret' => self::$secret,
            'id' => $profileId,
            'name' => 'Tester 2',
            'format' => 'json',
        ]]);
        self::assertStatus(200, $updated);
        self::assertSame('Tester 2', self::get('/profiles/profile', ['id' => $profileId])->json('profile.name'));

        self::assertStatus(200, self::adminRequest('DELETE', '/profiles/profile', ['id' => $profileId]));
    }

    public function testFavoriteLifecycle(): void
    {
        $file = self::uploadIntoNewCollection(self::textFixture());
        // The test owner favors its own file, so the GDPR owner delete also covers the favorite.
        $userId = self::$ownerId;

        $created = self::adminPost('/favorites/favorite', [
            'user_id' => $userId,
            'owner_id' => self::$ownerId,
            'collection_id' => $file['collection_id'],
            'file_id' => $file['id'],
        ]);
        self::assertStatus(200, $created);
        $favoriteId = (string)$created->json('favorite.id');

        self::assertStatus(200, self::get('/favorites/index', ['client_id' => self::$clientId, 'user_id' => $userId]));
        self::assertStatus(200, self::get('/favorites/favorite', ['id' => $favoriteId]));
        self::assertStatus(200, self::adminRequest('DELETE', '/favorites/favorite', ['id' => $favoriteId]));
    }
}
