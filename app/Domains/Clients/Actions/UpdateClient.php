<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\BuildsClientDetails;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class UpdateClient
{
    use BuildsClientDetails;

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

        return DB::transaction(function () use ($client, $type, $details): Client {
            $lockedClient = $this->lockActiveClient($client);
            $previousType = $lockedClient->type;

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

            return $lockedClient->refresh();
        }, attempts: 3);
    }
}
