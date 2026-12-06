<?php

namespace App\Domains\Clients\Data;

final readonly class ClientDuplicateIncompatibility
{
    /**
     * @param  list<ClientDuplicateComparedValue>  $values
     */
    public function __construct(
        public string $code,
        public string $description,
        public ClientDuplicateSignalReference $left,
        public ClientDuplicateSignalReference $right,
        public array $values,
    ) {}
}
