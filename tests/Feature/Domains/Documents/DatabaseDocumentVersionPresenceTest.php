<?php

use App\Domains\Documents\Models\DocumentVersion;
use App\Domains\Documents\Services\DatabaseDocumentVersionPresence;
use App\Domains\Documents\Services\DocumentVersionPresence;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

it('résout le port de présence vers l implémentation base de données', function (): void {
    expect(app(DocumentVersionPresence::class))
        ->toBeInstanceOf(DatabaseDocumentVersionPresence::class);
});

it('retrouve une version par son identifiant d opération', function (): void {
    $version = DocumentVersion::factory()->create();

    expect(app(DocumentVersionPresence::class)->check($version->storage_operation_id))
        ->toBeTrue();
});

it('retrouve une version dans une base SQLite fichier avec une transaction active', function (): void {
    $databasePath = tempnam(sys_get_temp_dir(), 'c2me-presence-');

    if ($databasePath === false) {
        test()->fail('Impossible de créer la base SQLite temporaire.');
    }

    $connectionName = 'presence_sqlite_file';

    config([
        "database.connections.{$connectionName}" => [
            'driver' => 'sqlite',
            'database' => $databasePath,
            'prefix' => '',
            'foreign_key_constraints' => true,
        ],
    ]);

    DB::purge($connectionName);
    $connection = DB::connection($connectionName);

    try {
        $connection->statement('create table document_versions (storage_operation_id varchar not null)');
        $connection->beginTransaction();
        $connection->table('document_versions')->insert([
            'storage_operation_id' => 'operation-file',
        ]);

        $pdo = $connection->getPdo();
        $presence = new DatabaseDocumentVersionPresence($connectionName);

        expect($presence->check('operation-file'))->toBeTrue()
            ->and($connection->transactionLevel())->toBe(1)
            ->and($connection->getPdo())->toBe($pdo);
    } finally {
        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }

        $connection->disconnect();
        DB::purge($connectionName);
        @unlink($databasePath);
    }
});

it('confirme l absence d une version inconnue', function (): void {
    expect(app(DocumentVersionPresence::class)->check((string) Str::uuid()))
        ->toBeFalse();
});

it('retourne null quand la vérification est impossible', function (): void {
    $presence = new DatabaseDocumentVersionPresence('connexion_inexistante');

    expect($presence->check((string) Str::uuid()))->toBeNull();
});

/**
 * These tests validate the independence decision: fresh connection, no active
 * transaction, distinct PDO, write PDO. They do not validate real MariaDB
 * purge/reconnect behavior; that requires an isolated integration test.
 */
function withDocumentPresenceManager(DatabaseManager $manager, callable $callback): mixed
{
    $originalManager = DB::getFacadeRoot();
    DB::swap($manager);

    try {
        return $callback();
    } finally {
        DB::swap($originalManager);
    }
}

it('utilise la nouvelle connexion en écriture après purge et reconnexion', function (): void {
    $failedPdo = new PDO('sqlite::memory:');
    $verificationPdo = new PDO('sqlite::memory:');

    $failedConnection = Mockery::mock(Connection::class);
    $failedConnection->shouldReceive('getDriverName')->once()->andReturn('mariadb');
    $failedConnection->shouldReceive('getRawPdo')->once()->andReturn($failedPdo);

    $query = Mockery::mock(Builder::class);
    $query->shouldReceive('useWritePdo')->once()->andReturnSelf();
    $query->shouldReceive('where')->once()->with('storage_operation_id', 'operation-1')->andReturnSelf();
    $query->shouldReceive('exists')->once()->andReturnTrue();

    $verificationConnection = Mockery::mock(Connection::class);
    $verificationConnection->shouldReceive('transactionLevel')->once()->andReturn(0);
    $verificationConnection->shouldReceive('getRawPdo')->once()->andReturn($verificationPdo);
    $verificationConnection->shouldReceive('table')->once()->with('document_versions')->andReturn($query);

    $manager = Mockery::mock(DatabaseManager::class);
    $manager->shouldReceive('connection')->once()->with('fake')->andReturn($failedConnection);
    $manager->shouldReceive('purge')->once()->with('fake');
    $manager->shouldReceive('reconnect')->once()->with('fake')->andReturn($verificationConnection);

    $result = withDocumentPresenceManager($manager, fn (): ?bool => (new DatabaseDocumentVersionPresence('fake'))->check('operation-1'));

    expect($result)->toBeTrue();
});

it('retourne null si la connexion de vérification est encore en transaction', function (): void {
    $failedConnection = Mockery::mock(Connection::class);
    $failedConnection->shouldReceive('getDriverName')->once()->andReturn('mariadb');
    $failedConnection->shouldReceive('getRawPdo')->once()->andReturn(new PDO('sqlite::memory:'));

    $verificationConnection = Mockery::mock(Connection::class);
    $verificationConnection->shouldReceive('transactionLevel')->once()->andReturn(1);
    $verificationConnection->shouldNotReceive('table');

    $manager = Mockery::mock(DatabaseManager::class);
    $manager->shouldReceive('connection')->once()->with('fake')->andReturn($failedConnection);
    $manager->shouldReceive('purge')->once()->with('fake');
    $manager->shouldReceive('reconnect')->once()->with('fake')->andReturn($verificationConnection);

    $result = withDocumentPresenceManager($manager, fn (): ?bool => (new DatabaseDocumentVersionPresence('fake'))->check('operation-1'));

    expect($result)->toBeNull();
});

it('retourne null si la reconnexion réutilise le même PDO', function (): void {
    $pdo = new PDO('sqlite::memory:');

    $failedConnection = Mockery::mock(Connection::class);
    $failedConnection->shouldReceive('getDriverName')->once()->andReturn('mariadb');
    $failedConnection->shouldReceive('getRawPdo')->once()->andReturn($pdo);

    $verificationConnection = Mockery::mock(Connection::class);
    $verificationConnection->shouldReceive('transactionLevel')->once()->andReturn(0);
    $verificationConnection->shouldReceive('getRawPdo')->once()->andReturn($pdo);
    $verificationConnection->shouldNotReceive('table');

    $manager = Mockery::mock(DatabaseManager::class);
    $manager->shouldReceive('connection')->once()->with('fake')->andReturn($failedConnection);
    $manager->shouldReceive('purge')->once()->with('fake');
    $manager->shouldReceive('reconnect')->once()->with('fake')->andReturn($verificationConnection);

    $result = withDocumentPresenceManager($manager, fn (): ?bool => (new DatabaseDocumentVersionPresence('fake'))->check('operation-1'));

    expect($result)->toBeNull();
});

it('retourne null si la reconnexion échoue', function (): void {
    $failedConnection = Mockery::mock(Connection::class);
    $failedConnection->shouldReceive('getDriverName')->once()->andReturn('mariadb');
    $failedConnection->shouldReceive('getRawPdo')->once()->andReturn(new PDO('sqlite::memory:'));

    $manager = Mockery::mock(DatabaseManager::class);
    $manager->shouldReceive('connection')->once()->with('fake')->andReturn($failedConnection);
    $manager->shouldReceive('purge')->once()->with('fake');
    $manager->shouldReceive('reconnect')->once()->with('fake')->andThrow(new RuntimeException('reconnexion impossible'));

    $result = withDocumentPresenceManager($manager, fn (): ?bool => (new DatabaseDocumentVersionPresence('fake'))->check('operation-1'));

    expect($result)->toBeNull();
});
