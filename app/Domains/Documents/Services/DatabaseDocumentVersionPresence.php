<?php

namespace App\Domains\Documents\Services;

use Closure;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use PDO;
use Throwable;

/**
 * Verifies a document version on a connection independent from the failed
 * transaction.
 *
 * Laravel's DB::purge() disconnects the resolved connection, resets both its
 * write and read PDO handles, and removes it from the connection manager.
 * DB::reconnect() then creates a fresh connection object and PDO from the
 * configuration. The verification also checks that the fresh connection is not
 * in a transaction and, when the previous PDO was resolved, that it is not the
 * same PDO object.
 *
 * The query explicitly uses the write PDO. This prevents a future read/write
 * split from checking a replica that has not yet received an ambiguous commit.
 *
 * SQLite databases, whether in-memory or file-backed, keep the current
 * connection. Purging a file-backed SQLite connection during a test would
 * discard the active transaction and make its uncommitted data invisible.
 * SQLite has no network-level commit ambiguity. On MySQL/MariaDB, the
 * purge/reconnect path is always used.
 *
 * Any failure to obtain an independent connection or to run the query returns
 * null: the caller must keep the file and report an orphan candidate.
 */
final class DatabaseDocumentVersionPresence implements DocumentVersionPresence
{
    public function __construct(
        private readonly ?string $connectionName = null,
    ) {}

    public function check(string $storageOperationId): ?bool
    {
        try {
            $connectionName = $this->connectionName ?? DB::getDefaultConnection();
            $connection = DB::connection($connectionName);

            if ($connection->getDriverName() === 'sqlite') {
                return $this->query($connection, $storageOperationId);
            }

            $previousPdo = $connection->getRawPdo();

            DB::purge($connectionName);

            $verification = DB::reconnect($connectionName);

            if ($verification->transactionLevel() > 0) {
                Log::warning('documents.store.version_presence_transactional_connection', [
                    'storage_operation_id' => $storageOperationId,
                ]);

                return null;
            }

            $verificationPdo = $verification->getRawPdo();

            if ($verificationPdo instanceof Closure) {
                $verificationPdo = $verification->getPdo();
            }

            if ($previousPdo instanceof PDO && $verificationPdo === $previousPdo) {
                Log::warning('documents.store.version_presence_same_pdo', [
                    'storage_operation_id' => $storageOperationId,
                ]);

                return null;
            }

            return $this->query($verification, $storageOperationId);
        } catch (Throwable $exception) {
            Log::warning('documents.store.version_presence_unverified', [
                'storage_operation_id' => $storageOperationId,
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    private function query(Connection $connection, string $storageOperationId): bool
    {
        return $connection->table('document_versions')
            ->useWritePdo()
            ->where('storage_operation_id', $storageOperationId)
            ->exists();
    }
}
