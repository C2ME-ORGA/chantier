<?php

namespace App\Domains\Clients\Data;

use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientInteraction;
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
        public ?ClientInteraction $interaction = null,
    ) {}

    public function occurredAt(): CarbonInterface
    {
        if ($this->interaction !== null) {
            return Carbon::parse($this->interaction->occurred_at);
        }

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
        return (int) ($this->note?->getKey() ?? $this->interaction?->getKey() ?? $this->log?->getKey() ?? 0);
    }

    public function sortRank(): int
    {
        if ($this->interaction !== null) {
            return 2;
        }

        return $this->note !== null ? 1 : 0;
    }
}
