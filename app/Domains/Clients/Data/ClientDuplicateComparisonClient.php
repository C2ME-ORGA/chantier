<?php

namespace App\Domains\Clients\Data;

/**
 * Minimal identification and availability state of one compared client.
 *
 * Rich client data is exposed by the optional ClientComparisonProfile when
 * the pair is comparable. This snapshot remains available for merged or
 * archived pairs, where the profile builder refuses or requires an explicit
 * archives mode.
 */
final readonly class ClientDuplicateComparisonClient
{
    public function __construct(
        public int $clientId,
        public ?string $reference,
        public ?string $type,
        public bool $archived,
        public bool $merged,
        public ?int $mergedIntoClientId,
    ) {}
}
