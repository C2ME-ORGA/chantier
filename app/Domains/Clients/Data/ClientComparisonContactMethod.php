<?php

namespace App\Domains\Clients\Data;

final readonly class ClientComparisonContactMethod
{
    public function __construct(
        public int $contactMethodId,
        public string $channel,
        public ?string $type,
        public string $value,
        public ?string $normalizedValue,
    ) {}
}
