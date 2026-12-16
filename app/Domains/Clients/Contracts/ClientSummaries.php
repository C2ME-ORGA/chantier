<?php

namespace App\Domains\Clients\Contracts;

use App\Domains\Clients\Services\ClientSummaryReader;
use App\Models\User;

/**
 * Contrat public de lecture des résumés d'identification client.
 *
 * Le contrat est en lecture seule, sans effet de bord. La permission de
 * consultation des clients est vérifiée avant toute requête.
 */
final class ClientSummaries
{
    public function __construct(
        private readonly ClientSummaryReader $reader,
    ) {}

    /**
     * @param  array<int>  $clientIds
     * @return array<int, ClientSummary> Résumés indexés par identifiant client.
     */
    public function read(User $actor, array $clientIds): array
    {
        return $this->reader->read($actor, $clientIds);
    }

    /**
     * @return array<int, ClientSummary> Clients actifs et non fusionnés indexés par identifiant.
     */
    public function searchAvailable(User $actor, string $search = '', int $limit = 50): array
    {
        return $this->reader->searchAvailable($actor, $search, $limit);
    }

    public function findAvailable(User $actor, int $clientId): ?ClientSummary
    {
        return $this->reader->findAvailable($actor, $clientId);
    }
}
