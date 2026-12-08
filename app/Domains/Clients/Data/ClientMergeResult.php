<?php

namespace App\Domains\Clients\Data;

use Carbon\CarbonInterface;

/**
 * Outcome of a successful client merge.
 */
final readonly class ClientMergeResult
{
    /**
     * @param  list<string>  $appliedDecisions
     * @param  array<string, int>  $transferred
     * @param  list<int>  $activityLogIds
     */
    public function __construct(
        public int $targetId,
        public int $sourceId,
        public CarbonInterface $mergedAt,
        public array $appliedDecisions,
        public array $transferred,
        public array $activityLogIds,
    ) {}
}
