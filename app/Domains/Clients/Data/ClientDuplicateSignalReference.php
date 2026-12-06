<?php

namespace App\Domains\Clients\Data;

final readonly class ClientDuplicateSignalReference
{
    public function __construct(
        public int $clientId,
        public string $recordType,
        public ?int $recordId,
        public ?string $ownerType = null,
        public ?int $ownerId = null,
    ) {}
}
