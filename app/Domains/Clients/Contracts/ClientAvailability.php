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
}
