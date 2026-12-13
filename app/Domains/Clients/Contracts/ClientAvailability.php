<?php

namespace App\Domains\Clients\Contracts;

use App\Domains\Clients\Services\ClientAvailabilityReader;

/**
 * Stable read contract exposing whether a client can receive documents.
 *
 * Consumers import this class only; no Eloquent model crosses the domain
 * boundary. The check is read-only and never creates or modifies a client.
 */
final class ClientAvailability
{
    public function __construct(
        private readonly ClientAvailabilityReader $reader,
    ) {}

    public function isAvailable(int $clientId): bool
    {
        return $this->reader->isAvailable($clientId);
    }

    /**
     * Locks and re-checks client availability inside the caller's transaction.
     *
     * The caller must have an active transaction. The row lock is held until
     * the transaction commits or rolls back, and must be acquired on the same
     * connection as the document insert.
     */
    public function lockAvailable(int $clientId): bool
    {
        return $this->reader->lockAvailable($clientId);
    }
}
