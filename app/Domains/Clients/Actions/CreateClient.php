<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\BuildsClientDetails;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Services\ClientActivityRecorder;
use App\Domains\Clients\Services\ClientCustomFieldRequirementValidator;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class CreateClient
{
    use BuildsClientDetails;

    public function __construct(
        private readonly UpdateClientCustomFieldValues $customFieldValues,
        private readonly ClientCustomFieldRequirementValidator $customFieldRequirements,
        private readonly ClientActivityRecorder $activityRecorder,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, array $data): Client
    {
        $this->authorize($actor, 'clients.clients.create', 'Vous n’êtes pas autorisé à créer un client.');

        $type = $this->clientType($data['type'] ?? null);
        $details = $type === 'company'
            ? $this->companyAttributes($data)
            : $this->individualAttributes($data);

        return DB::transaction(function () use ($actor, $data, $type, $details): Client {
            $client = Client::create(['type' => $type]);

            if ($type === 'company') {
                $client->companyDetails()->create($details);
            } else {
                $client->individualDetails()->create($details);
            }

            $this->applyCustomFieldValues($actor, $client, $data);

            $client = $client->refresh();

            $this->activityRecorder->recordCreated(
                $actor,
                $client,
                ClientActivityRecorder::ACTION_CLIENT_CREATED,
                $this->activityRecorder->snapshotClient($client),
                ['client_id' => (int) $client->getKey()],
            );

            return $client;
        });
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function applyCustomFieldValues(User $actor, Client $client, array $data): void
    {
        $values = $data['custom_fields'] ?? [];

        if (! is_array($values)) {
            throw ValidationException::withMessages([
                'custom_fields' => 'La structure des champs personnalisés est invalide.',
            ]);
        }

        if ($values !== []) {
            $this->customFieldValues->handle($actor, $client, $values);

            return;
        }

        $this->customFieldRequirements->assertSatisfied(
            $client,
            $actor->can('clients.champs_personnalises.update')
                ? null
                : 'Des champs personnalisés obligatoires doivent être régularisés par un utilisateur disposant des droits de modification des champs personnalisés.',
        );
    }
}
