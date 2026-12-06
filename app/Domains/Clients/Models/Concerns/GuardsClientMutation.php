<?php

namespace App\Domains\Clients\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Protects normal Eloquent writes against archived or merged client owners.
 *
 * The guard is applied by overriding Model::save(). It therefore also covers
 * saveQuietly(), updateQuietly(), update(), saveMany() and writes wrapped in
 * Model::withoutEvents(), as long as they go through Model::save().
 *
 * Query Builder and raw SQL writes are intentionally out of scope.
 */
trait GuardsClientMutation
{
    protected bool $clientMutationGuardBypassed = false;

    /**
     * @param  array<string, mixed>  $options
     */
    public function save(array $options = []): bool
    {
        if (! $this->clientMutationGuardBypassed) {
            $this->assertClientMutationAllowed();
        }

        return parent::save($options);
    }

    /**
     * Override in models that belong to the client aggregate.
     */
    protected function assertClientMutationAllowed(): void {}

    protected function withoutClientMutationGuard(callable $callback): mixed
    {
        $previous = $this->clientMutationGuardBypassed;
        $this->clientMutationGuardBypassed = true;

        try {
            return $callback();
        } finally {
            $this->clientMutationGuardBypassed = $previous;
        }
    }

    protected function rejectClientMutation(string $field, string $message): never
    {
        throw ValidationException::withMessages([$field => $message]);
    }

    protected function ensureActiveClientForMutation(int $clientId, string $field = 'client_id'): void
    {
        $clientClass = 'App\\Domains\\Clients\\Models\\Client';
        $client = $clientClass::withArchived()->find($clientId);

        if (! $client instanceof Model) {
            $this->rejectClientMutation($field, 'Le client parent est introuvable.');
        }

        if ($client->getAttribute('archived_at') !== null) {
            $this->rejectClientMutation($field, 'Le client parent est archivé : aucune modification n’est autorisée.');
        }

        if ($client->getAttribute('merged_into_client_id') !== null || $client->getAttribute('merged_at') !== null) {
            $this->rejectClientMutation($field, 'Le client parent est fusionné : aucune modification n’est autorisée.');
        }
    }

    protected function ensureActiveEstablishmentForMutation(int $establishmentId, string $field = 'client_establishment_id'): void
    {
        $establishmentClass = 'App\\Domains\\Clients\\Models\\ClientEstablishment';
        $establishment = $establishmentClass::withArchived()->find($establishmentId);

        if (! $establishment instanceof Model) {
            $this->rejectClientMutation($field, 'L’établissement parent est introuvable.');
        }

        $this->ensureActiveClientForMutation((int) $establishment->getAttribute('client_id'), $field);

        if ($establishment->getAttribute('archived_at') !== null) {
            $this->rejectClientMutation($field, 'L’établissement parent est archivé : aucune modification n’est autorisée.');
        }
    }

    protected function ensureActiveContactForMutation(int $contactId, string $field = 'client_contact_id'): void
    {
        $contactClass = 'App\\Domains\\Clients\\Models\\ClientContact';
        $contact = $contactClass::withArchived()->find($contactId);

        if (! $contact instanceof Model) {
            $this->rejectClientMutation($field, 'Le contact parent est introuvable.');
        }

        if ($contact->getAttribute('archived_at') !== null) {
            $this->rejectClientMutation($field, 'Le contact parent est archivé : aucune modification n’est autorisée.');
        }

        $clientId = $contact->getAttribute('client_id');
        if ($clientId !== null) {
            $this->ensureActiveClientForMutation((int) $clientId, $field);

            return;
        }

        $establishmentId = $contact->getAttribute('client_establishment_id');
        if ($establishmentId !== null) {
            $this->ensureActiveEstablishmentForMutation((int) $establishmentId, $field);

            return;
        }

        $this->rejectClientMutation($field, 'Le contact parent n’est rattaché à aucun client.');
    }

    protected function ensureActiveAddressForMutation(int $addressId, string $field = 'client_address_id'): void
    {
        $addressClass = 'App\\Domains\\Clients\\Models\\ClientAddress';
        $address = $addressClass::withArchived()->find($addressId);

        if (! $address instanceof Model) {
            $this->rejectClientMutation($field, 'L’adresse parente est introuvable.');
        }

        if ($address->getAttribute('archived_at') !== null) {
            $this->rejectClientMutation($field, 'L’adresse parente est archivée : aucune modification n’est autorisée.');
        }

        $clientId = $address->getAttribute('client_id');
        if ($clientId !== null) {
            $this->ensureActiveClientForMutation((int) $clientId, $field);

            return;
        }

        $establishmentId = $address->getAttribute('client_establishment_id');
        if ($establishmentId !== null) {
            $this->ensureActiveEstablishmentForMutation((int) $establishmentId, $field);

            return;
        }

        $this->rejectClientMutation($field, 'L’adresse parente n’est rattachée à aucun client.');
    }
}
