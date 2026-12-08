<?php

namespace App\Domains\Clients\Data;

/**
 * Read-only merge plan built by the preflight service.
 *
 * The same object is produced before the transaction, then rebuilt under lock
 * so the executor can compare both fingerprints and reject stale plans.
 */
final readonly class ClientMergePlan
{
    /**
     * @param  list<ClientMergeField>  $fields
     * @param  list<ClientMergeConflict>  $conflicts
     * @param  array<string, ClientMergeDecision>  $decisions
     */
    public function __construct(
        public int $targetId,
        public int $sourceId,
        public string $fingerprint,
        public array $fields,
        public array $conflicts,
        public array $decisions,
    ) {}

    /**
     * @return list<ClientMergeConflict>
     */
    public function blockingConflicts(): array
    {
        return array_values(array_filter(
            $this->conflicts,
            fn (ClientMergeConflict $conflict): bool => $this->isBlocking($conflict),
        ));
    }

    /**
     * @return list<ClientMergeConflict>
     */
    public function limitations(): array
    {
        return array_values(array_filter(
            $this->conflicts,
            static fn (ClientMergeConflict $conflict): bool => ! $conflict->blocking,
        ));
    }

    public function isExecutable(): bool
    {
        return $this->blockingConflicts() === [];
    }

    /**
     * A decision conflict is resolved as soon as its decision was accepted.
     */
    private function isBlocking(ClientMergeConflict $conflict): bool
    {
        if (! $conflict->blocking) {
            return false;
        }

        if (! $conflict->requiresDecision() || $conflict->fieldKey === null) {
            return true;
        }

        return ! isset($this->decisions[$conflict->fieldKey]);
    }

    /**
     * @return list<string>
     */
    public function blockingMessages(): array
    {
        return array_map(
            static fn (ClientMergeConflict $conflict): string => $conflict->message,
            $this->blockingConflicts(),
        );
    }

    public function field(string $key): ?ClientMergeField
    {
        foreach ($this->fields as $field) {
            if ($field->key === $key) {
                return $field;
            }
        }

        return null;
    }

    /**
     * Decision keys still expected from the caller.
     *
     * Accepted decisions are excluded so the list can be exposed as-is by the
     * future arbitration screen: once a decision is validated, it no longer
     * has to be supplied again.
     *
     * @return list<string>
     */
    public function requiredDecisionKeys(): array
    {
        $keys = [];

        foreach ($this->fields as $field) {
            if ($field->requiresDecision() && ! isset($this->decisions[$field->key])) {
                $keys[] = $field->key;
            }
        }

        foreach ($this->conflicts as $conflict) {
            if (! $conflict->requiresDecision() || $conflict->fieldKey === null) {
                continue;
            }

            if (! isset($this->decisions[$conflict->fieldKey])) {
                $keys[] = $conflict->fieldKey;
            }
        }

        return array_keys(array_flip($keys));
    }
}
