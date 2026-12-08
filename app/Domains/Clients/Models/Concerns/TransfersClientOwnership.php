<?php

namespace App\Domains\Clients\Models\Concerns;

use App\Domains\Clients\Models\Client;
use Illuminate\Validation\ValidationException;

/**
 * Controlled ownership transfer used only by the client merge engine.
 *
 * Archived records must keep their archive state while changing owner, which
 * the standard mutation guard forbids. This concern exposes the single narrow
 * write the merge needs: it only rewrites `client_id`, keeps every other
 * attribute untouched, and never disables the model saving hooks.
 *
 * Every precondition is checked again here so the method cannot be reused to
 * move a record from an invalid owner or towards an unavailable client.
 */
trait TransfersClientOwnership
{
    /**
     * True only while `transferOwnershipToClient()` writes the new owner.
     *
     * Models that revalidate business flags on save (for example the primary
     * contact uniqueness rule) can use it to ignore a flag that is merely
     * moved with its owner instead of being changed.
     */
    protected bool $clientOwnershipTransferInProgress = false;

    public function transferOwnershipToClient(Client $target): void
    {
        if ($this->getDirty() !== []) {
            throw ValidationException::withMessages([
                'client_id' => 'Cet enregistrement contient des modifications non enregistrées : le transfert est refusé.',
            ]);
        }

        $currentOwnerId = $this->currentOwnerIdentifier();

        if ($currentOwnerId === null) {
            throw ValidationException::withMessages([
                'client_id' => 'Cet enregistrement n’est rattaché à aucun client.',
            ]);
        }

        if ($currentOwnerId === (int) $target->getKey()) {
            throw ValidationException::withMessages([
                'client_id' => 'Cet enregistrement est déjà rattaché à la fiche cible.',
            ]);
        }

        $currentOwner = Client::withArchived()->find($currentOwnerId);

        if (! $currentOwner instanceof Client) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client propriétaire est introuvable.',
            ]);
        }

        if ($currentOwner->merged_into_client_id !== null || $currentOwner->merged_at !== null) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client propriétaire est fusionné : aucun transfert n’est autorisé.',
            ]);
        }

        if ($target->archived_at !== null) {
            throw ValidationException::withMessages([
                'target_client_id' => 'La fiche cible est archivée : elle ne peut pas recevoir de données.',
            ]);
        }

        if ($target->merged_into_client_id !== null || $target->merged_at !== null) {
            throw ValidationException::withMessages([
                'target_client_id' => 'La fiche cible est fusionnée : elle ne peut pas recevoir de données.',
            ]);
        }

        $this->clientOwnershipTransferInProgress = true;

        try {
            $this->withoutClientMutationGuard(function () use ($target): void {
                $this->forceFill(['client_id' => $target->getKey()]);
                $this->save();
            });
        } finally {
            $this->clientOwnershipTransferInProgress = false;
        }
    }

    public function isTransferringClientOwnership(): bool
    {
        return $this->clientOwnershipTransferInProgress;
    }

    private function currentOwnerIdentifier(): ?int
    {
        $identifier = $this->getAttribute('client_id');

        if (! is_numeric($identifier)) {
            return null;
        }

        $identifier = (int) $identifier;

        return $identifier > 0 ? $identifier : null;
    }
}
