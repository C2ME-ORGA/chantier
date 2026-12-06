<?php

namespace App\Domains\Clients\Data;

final readonly class ClientDuplicateDetectionResult
{
    /**
     * @param  list<ClientDuplicatePair>  $pairs
     */
    public function __construct(
        public int $examinedClients,
        public int $preselectedPairs,
        public int $pairsWithSignals,
        public int $pairsWithIncompatibilities,
        public array $pairs,
    ) {}
}
