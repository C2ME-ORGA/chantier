<?php

namespace App\Domains\Clients\Contracts;

use App\Domains\Clients\Services\ClientCommercialConditionsReader;

/**
 * Stable read contract exposing a client's commercial conditions to other domains.
 *
 * Consumers import this class and the public DTOs only; no Eloquent model
 * crosses the domain boundary. Reading never creates a sheet and never writes
 * an activity entry.
 */
final class ClientCommercialConditions
{
    public function __construct(
        private readonly ClientCommercialConditionsReader $reader,
    ) {}

    public function read(ClientCommercialConditionsQuery $query): ?ClientCommercialConditionsResult
    {
        return $this->reader->read($query);
    }
}
