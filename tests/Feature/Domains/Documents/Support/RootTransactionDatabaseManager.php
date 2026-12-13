<?php

namespace Tests\Feature\Domains\Documents\Support;

use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\DB;

/**
 * Simulates a root application transaction while the RefreshDatabase wrapper
 * remains active for cleanup. Eloquent keeps its real connection resolver; only
 * explicit DB facade calls go through this proxy.
 */
final class RootTransactionDatabaseManager extends DatabaseManager
{
    public function __construct(
        private readonly DatabaseManager $manager,
        private readonly ?Connection $connection = null,
    ) {}

    /**
     * @param  callable(): mixed  $callback
     */
    public static function withRootTransaction(callable $callback, ?Connection $connection = null): mixed
    {
        $originalManager = DB::getFacadeRoot();
        DB::swap(new self($originalManager, $connection));

        try {
            return $callback();
        } finally {
            DB::swap($originalManager);
        }
    }

    public function transactionLevel($name = null): int
    {
        return 0;
    }

    public function connection($name = null)
    {
        return $this->connection ?? $this->manager->connection($name);
    }

    public function getDefaultConnection()
    {
        return $this->manager->getDefaultConnection();
    }

    public function purge($name = null)
    {
        $this->manager->purge($name);
    }

    public function reconnect($name = null)
    {
        return $this->manager->reconnect($name);
    }
}
