<?php

namespace App\Domains\Clients\Data;

/**
 * One finding produced by the merge preflight.
 *
 * Blocking findings prevent any write. Non-blocking findings only document a
 * limitation of the merge, for example a SIREN that must stay on the source.
 */
final readonly class ClientMergeConflict
{
    /**
     * @param  list<int>  $recordIds
     */
    public function __construct(
        public ClientMergeConflictType $type,
        public string $message,
        public bool $blocking = true,
        public ?string $fieldKey = null,
        public ?string $recordType = null,
        public array $recordIds = [],
    ) {}

    public function requiresDecision(): bool
    {
        if (! $this->blocking || $this->fieldKey === null) {
            return false;
        }

        return in_array($this->type, [
            ClientMergeConflictType::PrimaryContact,
            ClientMergeConflictType::PrimaryAddressType,
            ClientMergeConflictType::PrimaryContactFunction,
        ], true);
    }
}
