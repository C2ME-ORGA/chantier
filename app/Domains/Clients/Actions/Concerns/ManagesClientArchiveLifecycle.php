<?php

namespace App\Domains\Clients\Actions\Concerns;

use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\ValidationException;

/**
 * Shared persistence helpers for the archive/restore lifecycle actions.
 *
 * They deliberately resolve records with withArchived(): an archived entity
 * must remain addressable by its own restore action. Authorization and parent
 * state checks are performed separately by each action.
 */
trait ManagesClientArchiveLifecycle
{
    use InteractsWithClientRelations;

    protected function lockClientForLifecycle(Client $client): Client
    {
        $lockedClient = Client::withArchived()
            ->whereKey($client->getKey())
            ->lockForUpdate()
            ->first();

        if (! $lockedClient instanceof Client) {
            throw ValidationException::withMessages([
                'client_id' => 'Le client est introuvable.',
            ]);
        }

        return $lockedClient;
    }

    protected function lockEstablishmentForLifecycle(Client $client, int $establishmentId): ClientEstablishment
    {
        $establishment = ClientEstablishment::withArchived()
            ->whereKey($establishmentId)
            ->where('client_id', $client->getKey())
            ->lockForUpdate()
            ->first();

        if (! $establishment instanceof ClientEstablishment) {
            throw ValidationException::withMessages([
                'id' => 'L’établissement est introuvable ou n’appartient pas à ce client.',
            ]);
        }

        return $establishment;
    }

    protected function lockContactForLifecycle(Client $client, int $contactId): ClientContact
    {
        $contact = ClientContact::withArchived()
            ->whereKey($contactId)
            ->where(function ($query) use ($client): void {
                $query->where('client_id', $client->getKey())
                    ->orWhereHas('establishment', fn ($establishment) => $establishment
                        ->withArchived()
                        ->where('client_id', $client->getKey()));
            })
            ->lockForUpdate()
            ->first();

        if (! $contact instanceof ClientContact) {
            throw ValidationException::withMessages([
                'id' => 'Le contact est introuvable ou n’appartient pas à ce client.',
            ]);
        }

        return $contact;
    }

    protected function lockAddressForLifecycle(Client $client, int $addressId): ClientAddress
    {
        $address = ClientAddress::withArchived()
            ->whereKey($addressId)
            ->where(function ($query) use ($client): void {
                $query->where('client_id', $client->getKey())
                    ->orWhereHas('establishment', fn ($establishment) => $establishment
                        ->withArchived()
                        ->where('client_id', $client->getKey()));
            })
            ->lockForUpdate()
            ->first();

        if (! $address instanceof ClientAddress) {
            throw ValidationException::withMessages([
                'id' => 'L’adresse est introuvable ou n’appartient pas à ce client.',
            ]);
        }

        return $address;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    protected function recordActivity(User $actor, Model $subject, string $action, array $context = []): void
    {
        ClientActivityLog::create([
            'subject_type' => $subject->getMorphClass(),
            'subject_id' => $subject->getKey(),
            'action' => $action,
            'actor_user_id' => $actor->getKey(),
            'occurred_at' => now(),
            'context' => $context === [] ? null : $context,
        ]);
    }
}
