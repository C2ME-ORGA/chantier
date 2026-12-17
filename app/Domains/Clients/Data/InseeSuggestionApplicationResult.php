<?php

namespace App\Domains\Clients\Data;

/**
 * Outcome of applying an INSEE suggestion to an existing payload.
 */
final readonly class InseeSuggestionApplicationResult
{
    public const REASON_FIELD_NOT_ALLOWED = 'field_not_allowed';

    public const REASON_PROPOSAL_MISSING = 'proposal_missing';

    public const REASON_DECISION_INVALID = 'decision_invalid';

    /**
     * @param  array<string, mixed>  $values
     * @param  list<string>  $appliedFields
     * @param  list<string>  $keptFields
     * @param  array<string, string>  $ignoredFields
     */
    public function __construct(
        public array $values,
        public array $appliedFields,
        public array $keptFields,
        public array $ignoredFields,
    ) {}
}
