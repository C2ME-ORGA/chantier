<?php

namespace App\Domains\Clients\Data;

use App\Domains\Clients\Models\ClientActivityLog;

final readonly class ClientActivityTimelineEntry
{
    public function __construct(
        public ClientActivityLog $log,
        public string $category,
        public string $subjectLabel,
    ) {}
}
