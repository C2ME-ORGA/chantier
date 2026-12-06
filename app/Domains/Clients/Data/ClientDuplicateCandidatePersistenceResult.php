<?php

namespace App\Domains\Clients\Data;

final readonly class ClientDuplicateCandidatePersistenceResult
{
    /**
     * @param  list<ClientDuplicateCandidatePersistenceError>  $errors
     */
    public function __construct(
        public int $created,
        public int $updated,
        public int $unchanged,
        public int $failed,
        public array $errors,
    ) {}

    public function processed(): int
    {
        return $this->created + $this->updated + $this->unchanged + $this->failed;
    }
}
