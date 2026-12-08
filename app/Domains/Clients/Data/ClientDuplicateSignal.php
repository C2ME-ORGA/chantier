<?php

namespace App\Domains\Clients\Data;

final readonly class ClientDuplicateSignal
{
    /**
     * @param  list<ClientDuplicateComparedValue>  $values
     */
    public function __construct(
        public string $code,
        public ClientDuplicateSignalCategory $category,
        public string $description,
        public ClientDuplicateSignalStrength $strength,
        public ClientDuplicateSignalReference $left,
        public ClientDuplicateSignalReference $right,
        public array $values,
    ) {}
}
