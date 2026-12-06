<?php

namespace App\Domains\Clients\Actions\Concerns;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Shared archive/restore lifecycle for client-owned records.
 *
 * Every operation is authorized server-side, runs in a transaction, locks the
 * client hierarchy before changing state, and appends the activity log in the
 * same transaction. Archive operations never cascade.
 */
trait ManagesClientArchiveLifecycle
{
    use InteractsWithClientRelations;

    protected function archiveClientEntity(User $actor, Client $client): bool
    {
        $this->authorize($actor, 'clients.clients.archive', 'Vous n’êtes pas autorisé à archiver ce client.');

        return DB::transaction(function () use ($actor, $client): bool {
            $locked = $this->lockClient((int) $client->getKey());
            $this->assertClientIsNotMerged($locked, 'Une fiche client fusionnée ne peut pas être archivée.');

            if ($locked->archived_at !== null) {
                return false;
            }

            $locked->archive();

            $this->recordActivity($locked, $actor, 'archived', [
                'client_id' => (int) $locked->getKey(),
            ]);

            return true;
        }, attempts: 3);
    }

    protected function restoreClientEntity(User $actor, Client $client): bool
    {
        $this->authorize($actor, 'clients.clients.restore', 'Vous n’êtes pas autorisé à restaurer ce client.');

        return DB::transaction(function () use ($actor, $client): bool {
            $locked = $this->lockClient((int) $client->getKey());
            $this->assertClientIsNotMerged($locked, 'Une fiche client fusionnée ne peut pas être restaurée comme une fiche indépendante.');

            if ($locked->archived_at === null) {
                return false;
            }

            $locked->restoreArchived();

            $this->recordActivity($locked, $actor, 'restored', [
                'client_id' => (int) $locked->getKey(),
            ]);

            return true;
        }, attempts: 3);
    }

    protected function archiveEstablishmentEntity(User $actor, ClientEstablishment $establishment): bool
    {
        $this->authorize($actor, 'clients.clients.archive', 'Vous n’êtes pas autorisé à archiver les établissements de ce client.');

        $clientId = (int) $establishment->client_id;

        return DB::transaction(function () use ($actor, $establishment, $clientId): bool {
            $lockedClient = $this->lockClient($clientId);
            $locked = $this->lockEstablishment((int) $establishment->getKey());

            $this->assertEstablishmentOwner($locked, $lockedClient);

            if ($locked->archived_at !== null) {
                return false;
            }

            $this->assertClientIsActiveForLifecycle($lockedClient);
            $locked->archive();

            $this->recordActivity($locked, $actor, 'archived', [
                'client_id' => $clientId,
                'client_establishment_id' => (int) $locked->getKey(),
            ]);

            return true;
        }, attempts: 3);
    }

    protected function restoreEstablishmentEntity(User $actor, ClientEstablishment $establishment): bool
    {
        $this->authorize($actor, 'clients.clients.restore', 'Vous n’êtes pas autorisé à restaurer les établissements de ce client.');

        $clientId = (int) $establishment->client_id;

        return DB::transaction(function () use ($actor, $establishment, $clientId): bool {
            $lockedClient = $this->lockClient($clientId);
            $locked = $this->lockEstablishment((int) $establishment->getKey());

            $this->assertEstablishmentOwner($locked, $lockedClient);

            if ($locked->archived_at === null) {
                return false;
            }

            $this->assertClientIsActiveForLifecycle($lockedClient);
            $locked->restoreArchived();

            $this->recordActivity($locked, $actor, 'restored', [
                'client_id' => $clientId,
                'client_establishment_id' => (int) $locked->getKey(),
            ]);

            return true;
        }, attempts: 3);
    }

    protected function archiveContactEntity(User $actor, ClientContact $contact): bool
    {
        $this->authorize($actor, 'clients.contacts.archive', 'Vous n’êtes pas autorisé à archiver les contacts de ce client.');

        $owner = $this->contactOwner($contact);

        return DB::transaction(function () use ($actor, $contact, $owner): bool {
            [$lockedClient, $lockedEstablishment] = $this->lockContactHierarchy($owner);
            $locked = $this->lockContact((int) $contact->getKey());
            $this->assertContactOwner($locked, $owner);

            if ($locked->archived_at !== null) {
                return false;
            }

            $this->assertClientIsActiveForLifecycle($lockedClient);
            $this->assertEstablishmentIsActiveForLifecycle($lockedEstablishment);
            $locked->archive();

            $this->recordActivity($locked, $actor, 'archived', $this->contactContext($owner));

            return true;
        }, attempts: 3);
    }

    protected function restoreContactEntity(User $actor, ClientContact $contact): bool
    {
        $this->authorize($actor, 'clients.contacts.restore', 'Vous n’êtes pas autorisé à restaurer les contacts de ce client.');

        $owner = $this->contactOwner($contact);

        return DB::transaction(function () use ($actor, $contact, $owner): bool {
            [$lockedClient, $lockedEstablishment] = $this->lockContactHierarchy($owner);
            $locked = $this->lockContact((int) $contact->getKey());
            $this->assertContactOwner($locked, $owner);

            if ($locked->archived_at === null) {
                return false;
            }

            $this->assertClientIsActiveForLifecycle($lockedClient);
            $this->assertEstablishmentIsActiveForLifecycle($lockedEstablishment);
            $this->assertNoPrimaryContactConflict($locked);
            $locked->restoreArchived();

            $this->recordActivity($locked, $actor, 'restored', $this->contactContext($owner));

            return true;
        }, attempts: 3);
    }

    protected function archiveAddressEntity(User $actor, ClientAddress $address): bool
    {
        $this->authorize($actor, 'clients.clients.archive', 'Vous n’êtes pas autorisé à archiver les adresses de ce client.');

        $owner = $this->addressOwner($address);

        return DB::transaction(function () use ($actor, $address, $owner): bool {
            [$lockedClient, $lockedEstablishment] = $this->lockAddressHierarchy($owner);
            $locked = $this->lockAddress((int) $address->getKey());
            $this->assertAddressOwner($locked, $owner);

            if ($locked->archived_at !== null) {
                return false;
            }

            $this->assertClientIsActiveForLifecycle($lockedClient);
            $this->assertEstablishmentIsActiveForLifecycle($lockedEstablishment);
            $locked->archive();

            $this->recordActivity($locked, $actor, 'archived', $this->addressContext($owner));

            return true;
        }, attempts: 3);
    }

    protected function restoreAddressEntity(User $actor, ClientAddress $address): bool
    {
        $this->authorize($actor, 'clients.clients.restore', 'Vous n’êtes pas autorisé à restaurer les adresses de ce client.');

        $owner = $this->addressOwner($address);

        return DB::transaction(function () use ($actor, $address, $owner): bool {
            [$lockedClient, $lockedEstablishment] = $this->lockAddressHierarchy($owner);
            $locked = $this->lockAddress((int) $address->getKey());
            $this->assertAddressOwner($locked, $owner);

            if ($locked->archived_at === null) {
                return false;
            }

            $this->assertClientIsActiveForLifecycle($lockedClient);
            $this->assertEstablishmentIsActiveForLifecycle($lockedEstablishment);
            $this->assertNoPrimaryAddressConflict($locked);
            $locked->restoreArchived();

            $this->recordActivity($locked, $actor, 'restored', $this->addressContext($owner));

            return true;
        }, attempts: 3);
    }

    private function lockClient(int $clientId): Client
    {
        $client = Client::withArchived()
            ->whereKey($clientId)
            ->lockForUpdate()
            ->first();

        if (! $client instanceof Client) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client est introuvable.',
            ]);
        }

        return $client;
    }

    private function lockEstablishment(int $establishmentId): ClientEstablishment
    {
        $establishment = ClientEstablishment::withArchived()
            ->whereKey($establishmentId)
            ->lockForUpdate()
            ->first();

        if (! $establishment instanceof ClientEstablishment) {
            throw ValidationException::withMessages([
                'client_establishment_id' => 'L’établissement est introuvable.',
            ]);
        }

        return $establishment;
    }

    private function lockContact(int $contactId): ClientContact
    {
        $contact = ClientContact::withArchived()
            ->whereKey($contactId)
            ->lockForUpdate()
            ->first();

        if (! $contact instanceof ClientContact) {
            throw ValidationException::withMessages([
                'id' => 'Le contact est introuvable.',
            ]);
        }

        return $contact;
    }

    private function lockAddress(int $addressId): ClientAddress
    {
        $address = ClientAddress::withArchived()
            ->whereKey($addressId)
            ->lockForUpdate()
            ->first();

        if (! $address instanceof ClientAddress) {
            throw ValidationException::withMessages([
                'id' => 'L’adresse est introuvable.',
            ]);
        }

        return $address;
    }

    /**
     * @return array{client_id: int, client_establishment_id: int|null}
     */
    private function contactOwner(ClientContact $contact): array
    {
        if ($contact->client_id !== null) {
            return [
                'client_id' => (int) $contact->client_id,
                'client_establishment_id' => null,
            ];
        }

        if ($contact->client_establishment_id === null) {
            throw ValidationException::withMessages([
                'client_id' => 'Le contact n’est rattaché à aucun client.',
            ]);
        }

        $establishment = ClientEstablishment::withArchived()->find((int) $contact->client_establishment_id);

        if (! $establishment instanceof ClientEstablishment) {
            throw ValidationException::withMessages([
                'client_establishment_id' => 'L’établissement de rattachement du contact est introuvable.',
            ]);
        }

        return [
            'client_id' => (int) $establishment->client_id,
            'client_establishment_id' => (int) $establishment->getKey(),
        ];
    }

    /**
     * @return array{client_id: int, client_establishment_id: int|null}
     */
    private function addressOwner(ClientAddress $address): array
    {
        if ($address->client_id !== null) {
            return [
                'client_id' => (int) $address->client_id,
                'client_establishment_id' => null,
            ];
        }

        if ($address->client_establishment_id === null) {
            throw ValidationException::withMessages([
                'client_id' => 'L’adresse n’est rattachée à aucun client.',
            ]);
        }

        $establishment = ClientEstablishment::withArchived()->find((int) $address->client_establishment_id);

        if (! $establishment instanceof ClientEstablishment) {
            throw ValidationException::withMessages([
                'client_establishment_id' => 'L’établissement de rattachement de l’adresse est introuvable.',
            ]);
        }

        return [
            'client_id' => (int) $establishment->client_id,
            'client_establishment_id' => (int) $establishment->getKey(),
        ];
    }

    /**
     * @param  array{client_id: int, client_establishment_id: int|null}  $owner
     * @return array{0: Client, 1: ClientEstablishment|null}
     */
    private function lockContactHierarchy(array $owner): array
    {
        $client = $this->lockClient($owner['client_id']);
        $establishment = $owner['client_establishment_id'] === null
            ? null
            : $this->lockEstablishment($owner['client_establishment_id']);

        return [$client, $establishment];
    }

    /**
     * @param  array{client_id: int, client_establishment_id: int|null}  $owner
     * @return array{0: Client, 1: ClientEstablishment|null}
     */
    private function lockAddressHierarchy(array $owner): array
    {
        $client = $this->lockClient($owner['client_id']);
        $establishment = $owner['client_establishment_id'] === null
            ? null
            : $this->lockEstablishment($owner['client_establishment_id']);

        return [$client, $establishment];
    }

    /**
     * @param  array{client_id: int, client_establishment_id: int|null}  $owner
     */
    private function assertContactOwner(ClientContact $contact, array $owner): void
    {
        $currentClientId = $contact->client_id === null ? null : (int) $contact->client_id;
        $currentEstablishmentId = $contact->client_establishment_id === null ? null : (int) $contact->client_establishment_id;

        if ($currentClientId !== ($owner['client_establishment_id'] === null ? $owner['client_id'] : null)
            || $currentEstablishmentId !== $owner['client_establishment_id']) {
            throw ValidationException::withMessages([
                'client_id' => 'Le rattachement du contact a changé pendant l’opération.',
            ]);
        }
    }

    /**
     * @param  array{client_id: int, client_establishment_id: int|null}  $owner
     */
    private function assertAddressOwner(ClientAddress $address, array $owner): void
    {
        $currentClientId = $address->client_id === null ? null : (int) $address->client_id;
        $currentEstablishmentId = $address->client_establishment_id === null ? null : (int) $address->client_establishment_id;

        if ($currentClientId !== ($owner['client_establishment_id'] === null ? $owner['client_id'] : null)
            || $currentEstablishmentId !== $owner['client_establishment_id']) {
            throw ValidationException::withMessages([
                'client_id' => 'Le rattachement de l’adresse a changé pendant l’opération.',
            ]);
        }
    }

    private function assertEstablishmentOwner(ClientEstablishment $establishment, Client $client): void
    {
        if ((int) $establishment->client_id !== (int) $client->getKey()) {
            throw ValidationException::withMessages([
                'client_id' => 'Le rattachement de l’établissement a changé pendant l’opération.',
            ]);
        }
    }

    private function assertClientIsNotMerged(Client $client, string $message): void
    {
        if ($client->merged_into_client_id !== null || $client->merged_at !== null) {
            throw ValidationException::withMessages([
                'client_id' => $message,
            ]);
        }
    }

    private function assertClientIsActiveForLifecycle(Client $client): void
    {
        if ($client->archived_at !== null) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client parent est archivé : cette opération est interdite.',
            ]);
        }

        if ($client->merged_into_client_id !== null || $client->merged_at !== null) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client parent est fusionné : cette opération est interdite.',
            ]);
        }
    }

    private function assertEstablishmentIsActiveForLifecycle(?ClientEstablishment $establishment): void
    {
        if ($establishment instanceof ClientEstablishment && $establishment->archived_at !== null) {
            throw ValidationException::withMessages([
                'client_establishment_id' => 'L’établissement parent est archivé : cette opération est interdite.',
            ]);
        }
    }

    private function assertNoPrimaryContactConflict(ClientContact $contact): void
    {
        if (! $contact->is_primary) {
            return;
        }

        $clientId = $this->contactOwner($contact)['client_id'];

        $conflict = ClientContact::query()
            ->where('is_primary', true)
            ->whereKeyNot($contact->getKey())
            ->where(function ($query) use ($clientId): void {
                $query->where('client_id', $clientId)
                    ->orWhereIn(
                        'client_establishment_id',
                        ClientEstablishment::query()
                            ->where('client_id', $clientId)
                            ->select('id'),
                    );
            })
            ->exists();

        if ($conflict) {
            throw ValidationException::withMessages([
                'is_primary' => 'Un contact principal actif existe déjà pour ce client.',
            ]);
        }
    }

    private function assertNoPrimaryAddressConflict(ClientAddress $address): void
    {
        $primaryTypeIds = $address->typeAssignments()
            ->where('is_primary', true)
            ->pluck('client_address_type_id')
            ->map(static fn (mixed $typeId): int => (int) $typeId)
            ->unique()
            ->values();

        if ($primaryTypeIds->isEmpty()) {
            return;
        }

        foreach ($primaryTypeIds as $typeId) {
            $query = ClientAddress::query()
                ->whereKeyNot($address->getKey())
                ->whereHas('typeAssignments', function ($assignmentQuery) use ($typeId): void {
                    $assignmentQuery->where('client_address_type_id', $typeId)
                        ->where('is_primary', true);
                });

            if ($address->client_id !== null) {
                $query->where('client_id', (int) $address->client_id);
            } else {
                $query->where('client_establishment_id', (int) $address->client_establishment_id);
            }

            if ($query->exists()) {
                throw ValidationException::withMessages([
                    'types' => 'Une adresse principale active existe déjà pour l’un des types de cette adresse.',
                ]);
            }
        }
    }

    /**
     * @param  array{client_id: int, client_establishment_id: int|null}  $owner
     * @return array<string, int>
     */
    private function contactContext(array $owner): array
    {
        $context = ['client_id' => $owner['client_id']];

        if ($owner['client_establishment_id'] !== null) {
            $context['client_establishment_id'] = $owner['client_establishment_id'];
        }

        return $context;
    }

    /**
     * @param  array{client_id: int, client_establishment_id: int|null}  $owner
     * @return array<string, int>
     */
    private function addressContext(array $owner): array
    {
        $context = ['client_id' => $owner['client_id']];

        if ($owner['client_establishment_id'] !== null) {
            $context['client_establishment_id'] = $owner['client_establishment_id'];
        }

        return $context;
    }

    /**
     * @param  array<string, int>  $context
     */
    private function recordActivity(Model $subject, User $actor, string $action, array $context): void
    {
        ClientActivityLog::create([
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'action' => $action,
            'actor_user_id' => $actor->getKey(),
            'occurred_at' => now(),
            'context' => $context,
        ]);
    }
}
