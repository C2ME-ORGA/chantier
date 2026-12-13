<?php

namespace Tests\Feature\Domains\Documents\Support;

use App\Domains\Documents\Services\DocumentVersionPresence;

final class StoreDocumentFakePresence implements DocumentVersionPresence
{
    public int $calls = 0;

    public function __construct(
        private readonly ?bool $result,
    ) {}

    public function check(string $storageOperationId): ?bool
    {
        $this->calls++;

        return $this->result;
    }
}
