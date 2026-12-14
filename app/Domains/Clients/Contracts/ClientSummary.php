<?php

namespace App\Domains\Clients\Contracts;

/**
 * Résumé public d'un client destiné aux consommateurs inter-domaines.
 *
 * Aucune donnée Eloquent interne n'est exposée ; seules les informations
 * d'identification nécessaires à l'affichage sont transportées.
 */
final readonly class ClientSummary
{
    public function __construct(
        public int $id,
        public string $reference,
        public string $displayName,
        public string $type,
    ) {}
}
