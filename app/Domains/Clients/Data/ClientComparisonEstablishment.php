<?php

namespace App\Domains\Clients\Data;

final readonly class ClientComparisonEstablishment
{
    public function __construct(
        public int $establishmentId,
        public ?string $name,
        public ?string $normalizedName,
        public ?string $siret,
        public ?string $normalizedSiret,
    ) {}
}
