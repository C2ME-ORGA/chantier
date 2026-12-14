<?php

namespace App\Domains\Clients\Data;

use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientNote;
use Carbon\CarbonInterface;
use Illuminate\Support\Carbon;

final readonly class ClientActivityTimelineEntry
{
    public function __construct(
        public ?ClientActivityLog $log,
        public string $category,
        public string $subjectLabel,
        public ?ClientNote $note = null,
    ) {}

    public function occurredAt(): CarbonInterface
    {
        if ($this->note !== null) {
            return Carbon::parse($this->note->noted_at);
        }

        if ($this->log !== null) {
            return $this->log->occurred_at;
        }

        return Carbon::createFromTimestamp(0);
    }

    public function identifier(): int
    {
        return (int) ($this->note?->getKey() ?? $this->log?->getKey() ?? 0);
    }

    public function sortRank(): int
    {
        return $this->note !== null ? 1 : 0;
    }
}
