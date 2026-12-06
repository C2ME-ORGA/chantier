<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\InteractsWithClientRelations;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientContact;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class UpdateClientContact
{
    use InteractsWithClientRelations;

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, Client $client, int $contactId, array $data): ClientContact
    {
        $this->authorize($actor, 'clients.contacts.update', 'Vous n’êtes pas autorisé à modifier les contacts de ce client.');

        $lastName = $this->requiredString(
            $data['last_name'] ?? null,
            'last_name',
            'Le nom du contact est obligatoire.',
        );

        $methods = $this->normalizeContactMethods($data['methods'] ?? []);

        return DB::transaction(function () use ($client, $contactId, $data, $lastName, $methods): ClientContact {
            $lockedClient = $this->lockActiveClient($client);
            $contact = $this->resolveContact($lockedClient, $contactId, lockForUpdate: true);
            $this->assertContactParentIsActiveForUpdate($lockedClient, $contact);

            $this->assignContactOwner($contact, $lockedClient, $data['client_establishment_id'] ?? null);
            $contact->title = $this->stringOrNull($data['title'] ?? null);
            $contact->first_name = $this->stringOrNull($data['first_name'] ?? null);
            $contact->last_name = $lastName;
            $contact->job_title = $this->stringOrNull($data['job_title'] ?? null);
            $contact->is_primary = $this->boolValue($data['is_primary'] ?? false);
            $contact->save();

            $this->saveContactMethods($contact, $methods, allowExisting: true);

            return $contact->refresh();
        }, attempts: 3);
    }
}
