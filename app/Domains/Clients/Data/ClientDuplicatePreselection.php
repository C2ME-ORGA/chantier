<?php

namespace App\Domains\Clients\Data;

final readonly class ClientDuplicatePreselection
{
    /**
     * @param  list<string>  $keys
     */
    public function __construct(
        public ClientComparisonProfile $firstProfile,
        public ClientComparisonProfile $secondProfile,
        public array $keys,
    ) {}
}
