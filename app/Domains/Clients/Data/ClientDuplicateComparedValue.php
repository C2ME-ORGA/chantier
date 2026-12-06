<?php

namespace App\Domains\Clients\Data;

final readonly class ClientDuplicateComparedValue
{
    public function __construct(
        public string $field,
        public ?string $leftOriginal,
        public ?string $leftNormalized,
        public ?string $rightOriginal,
        public ?string $rightNormalized,
    ) {}
}
