<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\InteractsWithClientRelations;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Illuminate\Validation\ValidationException;

final class UpdateClientEstablishment
{
    use InteractsWithClientRelations;

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, Client $client, int $establishmentId, array $data): ClientEstablishment
    {
        $this->authorize($actor, 'clients.clients.update', 'Vous n’êtes pas autorisé à modifier les établissements de ce client.');

        $client = $this->activeClient($client);
        $establishment = $this->resolveEstablishment($client, $establishmentId);

        if (! $establishment instanceof ClientEstablishment) {
            throw ValidationException::withMessages([
                'id' => 'L’établissement est introuvable ou archivé.',
            ]);
        }

        if ($client->type !== 'company') {
            throw ValidationException::withMessages([
                'client_id' => 'Un établissement ne peut être rattaché qu’à un client de type entreprise.',
            ]);
        }

        $establishment->name = $this->stringOrNull($data['name'] ?? null);
        $establishment->siret = $this->stringOrNull($data['siret'] ?? null);
        $establishment->is_head_office = $this->boolValue($data['is_head_office'] ?? false);
        $establishment->save();

        return $establishment->refresh();
    }
}
