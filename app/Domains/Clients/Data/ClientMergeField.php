<?php

namespace App\Domains\Clients\Data;

/**
 * Read-only arbitration value of one client field.
 *
 * Values are exposed as raw strings so the comparison never depends on model
 * casts. `decisionAllowed` is false for fields that cannot be transferred
 * because an existing unique constraint would be bypassed (SIREN, VAT number).
 */
final readonly class ClientMergeField
{
    public function __construct(
        public string $key,
        public string $label,
        public ?string $targetValue,
        public ?string $sourceValue,
        public ClientMergeFieldState $state,
        public bool $decisionAllowed = true,
        public ?int $customFieldDefinitionId = null,
        public ?string $typeLabel = null,
        public ?bool $decisionRequired = null,
        public ?string $targetDisplayValue = null,
        public ?string $sourceDisplayValue = null,
    ) {}

    public function isCustomField(): bool
    {
        return $this->customFieldDefinitionId !== null;
    }

    public function requiresDecision(): bool
    {
        if (! $this->decisionAllowed) {
            return false;
        }

        if ($this->decisionRequired !== null) {
            return $this->decisionRequired;
        }

        return $this->state === ClientMergeFieldState::SourceOnly
            || $this->state === ClientMergeFieldState::Different;
    }
}
