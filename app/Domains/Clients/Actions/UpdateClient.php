<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\BuildsClientDetails;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Services\ClientActivityRecorder;
use App\Domains\Clients\Services\ClientCustomFieldRequirementValidator;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateClient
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
    public function handle(User $actor, Client $client, array $data): Client
    {
        $this->authorize($actor, 'clients.clients.update', 'Vous n’êtes pas autorisé à modifier ce client.');

        $type = $this->clientType($data['type'] ?? null);

        $details = $type === 'company'
            ? $this->companyAttributes($data)
            : $this->individualAttributes($data);

        return DB::transaction(function () use ($actor, $client, $data, $type, $details): Client {
            $lockedClient = $this->lockActiveClient($client);
            $previousType = $lockedClient->type;
            $before = $this->activityRecorder->snapshotClient($lockedClient);

            // Direct contacts and addresses are valid for both client types.
            // Establishment-bound records cannot exist without an establishment,
            // so the establishment check covers both associated collections.
            if (
                $previousType !== $type
                && $previousType === 'company'
                && ClientEstablishment::withArchived()
                    ->where('client_id', $lockedClient->getKey())
                    ->exists()
            ) {
                throw ValidationException::withMessages([
                    'type' => 'Ce client ne peut pas être converti en particulier tant qu’il possède des établissements.',
                ]);
            }

            if ($previousType !== $type) {
                $lockedClient->type = $type;
                $lockedClient->save();

                if ($previousType === 'company') {
                    $lockedClient->companyDetails()->first()?->delete();
                } else {
                    $lockedClient->individualDetails()->first()?->delete();
                }
            }

            if ($type === 'company') {
                $lockedClient->companyDetails()->updateOrCreate([], $details);
            } else {
                $lockedClient->individualDetails()->updateOrCreate([], $details);
            }

            $this->applyCustomFieldValues($actor, $lockedClient, $data);

            $lockedClient = $lockedClient->refresh();

            $this->activityRecorder->recordUpdated(
                $actor,
                $lockedClient,
                ClientActivityRecorder::ACTION_CLIENT_UPDATED,
                $before,
                $this->activityRecorder->snapshotClient($lockedClient),
                ['client_id' => (int) $lockedClient->getKey()],
            );

            return $lockedClient;
        }, attempts: 3);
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
