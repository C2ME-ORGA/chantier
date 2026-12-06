<?php

namespace App\Domains\Clients\Data;

final readonly class ClientDuplicatePair
{
    /**
     * @param  list<ClientDuplicateSignal>  $signals
     * @param  list<ClientDuplicateIncompatibility>  $incompatibilities
     */
    public function __construct(
        public int $firstClientId,
        public int $secondClientId,
        public ClientComparisonProfile $firstProfile,
        public ClientComparisonProfile $secondProfile,
        public array $signals,
        public array $incompatibilities,
    ) {}

    public function hasSignals(): bool
    {
        return $this->signals !== [];
    }

    public function hasIncompatibilities(): bool
    {
        return $this->incompatibilities !== [];
    }
}
