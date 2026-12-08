<?php

namespace App\Domains\Clients\Data;

/**
 * Read-only comparison of one duplicate candidate.
 *
 * `reasons` is the historical snapshot persisted at detection time.
 * `fields` and `incompatibilities` describe the current client records. The
 * two sources are deliberately kept separate and are never merged.
 */
final readonly class ClientDuplicateCandidateComparison
{
    /**
     * @param  list<ClientDuplicateComparisonField>  $fields
     * @param  list<ClientDuplicateIncompatibility>  $incompatibilities
     */
    public function __construct(
        public ClientDuplicateComparisonClient $firstClient,
        public ClientDuplicateComparisonClient $secondClient,
        public ?ClientComparisonProfile $firstProfile,
        public ?ClientComparisonProfile $secondProfile,
        public ClientDuplicateCandidateComparisonState $state,
        public array $fields,
        public array $incompatibilities,
        public ClientDuplicateCandidateReasons $reasons,
        public ?string $score,
        public ?ClientDuplicateLevel $level,
        public ?ClientDuplicateCandidateStatus $status,
    ) {}

    public function isComparable(): bool
    {
        return $this->state === ClientDuplicateCandidateComparisonState::Comparable;
    }
}
