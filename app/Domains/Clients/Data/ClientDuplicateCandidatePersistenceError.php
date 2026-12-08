<?php

namespace App\Domains\Clients\Data;

final readonly class ClientDuplicateCandidatePersistenceError
{
    public function __construct(
        public int $firstClientId,
        public int $secondClientId,
        public string $message,
    ) {}
}
