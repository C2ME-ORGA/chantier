<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\InteractsWithClientRelations;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Services\ClientActivityRecorder;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateClientEstablishment
{
    use InteractsWithClientRelations;

    public function __construct(
        private readonly ClientActivityRecorder $activityRecorder,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, Client $client, int $establishmentId, array $data): ClientEstablishment
    {
        $this->authorize($actor, 'clients.clients.update', 'Vous n’êtes pas autorisé à modifier les établissements de ce client.');

        return DB::transaction(function () use ($actor, $client, $establishmentId, $data): ClientEstablishment {
            $lockedClient = $this->lockActiveClient($client);
            $establishment = $this->resolveEstablishment($lockedClient, $establishmentId, lockForUpdate: true);

            if (! $establishment instanceof ClientEstablishment) {
                throw ValidationException::withMessages([
                    'id' => 'L’établissement est introuvable ou archivé.',
                ]);
            }

            if ($lockedClient->type !== 'company') {
                throw ValidationException::withMessages([
                    'client_id' => 'Un établissement ne peut être rattaché qu’à un client de type entreprise.',
                ]);
            }

            $before = $this->activityRecorder->snapshotEstablishment($establishment);

            $establishment->name = $this->stringOrNull($data['name'] ?? null);
            $establishment->siret = $this->stringOrNull($data['siret'] ?? null);
            $establishment->is_head_office = $this->boolValue($data['is_head_office'] ?? false);
            $establishment->save();

            $establishment = $establishment->refresh();

            $this->activityRecorder->recordUpdated(
                $actor,
                $establishment,
                ClientActivityRecorder::ACTION_ESTABLISHMENT_UPDATED,
                $before,
                $this->activityRecorder->snapshotEstablishment($establishment),
                [
                    'client_id' => (int) $lockedClient->getKey(),
                    'client_establishment_id' => (int) $establishment->getKey(),
                ],
            );

            return $establishment;
        }, attempts: 3);
    }
}
