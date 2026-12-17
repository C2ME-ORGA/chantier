<?php

namespace App\Domains\Clients\Contracts;

use App\Domains\Clients\Services\ClientSummaryReader;

/**
 * Contrat public de résolution des noms d'affichage clients pour les
 * traitements système sans acteur authentifié.
 *
 * Utilisé par le domaine Documents pour les alertes d'échéance planifiées. Le
 * contrat reste en lecture seule et n'expose aucun modèle Eloquent. Les clients
 * archivés restent résolus afin de conserver un historique lisible.
 */
final class ClientDisplayNames
{
    public function __construct(
        private readonly ClientSummaryReader $reader,
    ) {}

    /**
     * @param  array<int>  $clientIds
     * @return array<int, string> Noms d'affichage indexés par identifiant client.
     */
    public function read(array $clientIds): array
    {
        return $this->reader->displayNamesForSystem($clientIds);
    }
}
