<?php

namespace App\Domains\Clients\Contracts;

use InvalidArgumentException;

/**
 * Input of the client commercial conditions read contract.
 */
final readonly class ClientCommercialConditionsQuery
{
    public function __construct(
        public int $clientId,
    ) {
        if ($clientId <= 0) {
            throw new InvalidArgumentException('L’identifiant du client doit être un entier strictement positif.');
        }
    }
}
