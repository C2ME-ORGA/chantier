<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\InteractsWithClientRelations;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Services\ClientActivityRecorder;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class CreateClientContact
{
    use InteractsWithClientRelations;

    public function __construct(
        private readonly ClientActivityRecorder $activityRecorder,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, Client $client, array $data): ClientContact
    {
        $this->authorize($actor, 'clients.contacts.create', 'Vous n’êtes pas autorisé à créer un contact pour ce client.');

        $lastName = $this->requiredString(
            $data['last_name'] ?? null,
            'last_name',
            'Le nom du contact est obligatoire.',
        );

        $methods = $this->normalizeContactMethods($data['methods'] ?? []);

        return DB::transaction(function () use ($actor, $client, $data, $lastName, $methods): ClientContact {
            $lockedClient = $this->lockActiveClient($client);

            $contact = new ClientContact;
            $this->assignContactOwner($contact, $lockedClient, $data['client_establishment_id'] ?? null);
            $contact->title = $this->stringOrNull($data['title'] ?? null);
            $contact->first_name = $this->stringOrNull($data['first_name'] ?? null);
            $contact->last_name = $lastName;
            $contact->job_title = $this->stringOrNull($data['job_title'] ?? null);
            $contact->is_primary = $this->boolValue($data['is_primary'] ?? false);
            $contact->save();

            $this->saveContactMethods($contact, $methods);

            $contact = $contact->refresh();

            $this->activityRecorder->recordCreated(
                $actor,
                $contact,
                ClientActivityRecorder::ACTION_CONTACT_CREATED,
                $this->activityRecorder->snapshotContact($contact),
                [
                    'client_id' => (int) $lockedClient->getKey(),
                    'client_establishment_id' => $contact->client_establishment_id === null
                        ? null
                        : (int) $contact->client_establishment_id,
                    'client_contact_id' => (int) $contact->getKey(),
                ],
            );

            return $contact;
        }, attempts: 3);
    }
}
