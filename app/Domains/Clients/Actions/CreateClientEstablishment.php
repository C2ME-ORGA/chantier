<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\InteractsWithClientRelations;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Illuminate\Validation\ValidationException;

final class CreateClientEstablishment
{
    use InteractsWithClientRelations;

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, Client $client, array $data): ClientEstablishment
    {
        $this->authorize($actor, 'clients.clients.update', 'Vous n’êtes pas autorisé à modifier les établissements de ce client.');

        $client = $this->activeClient($client);

        if ($client->type !== 'company') {
            throw ValidationException::withMessages([
                'client_id' => 'Un établissement ne peut être rattaché qu’à un client de type entreprise.',
            ]);
        }

        $establishment = new ClientEstablishment;
        $establishment->client_id = $client->getKey();
        $establishment->name = $this->stringOrNull($data['name'] ?? null);
        $establishment->siret = $this->stringOrNull($data['siret'] ?? null);
        $establishment->is_head_office = $this->boolValue($data['is_head_office'] ?? false);
        $establishment->save();

        return $establishment->refresh();
    }
}
