<?php

namespace App\Domains\Clients\Data;

final readonly class ClientDuplicateComparisonField
{
    public function __construct(
        public string $key,
        public string $label,
        public ?string $leftOriginal,
        public ?string $rightOriginal,
        public ?string $leftNormalized,
        public ?string $rightNormalized,
        public ClientDuplicateComparisonFieldState $state,
    ) {}
}
