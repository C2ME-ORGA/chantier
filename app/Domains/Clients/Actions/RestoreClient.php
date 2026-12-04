<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RestoreClient
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, Client $client): Client
    {
        $this->authorize($actor, 'clients.clients.restore', 'Vous n’êtes pas autorisé à restaurer ce client.');

        return DB::transaction(function () use ($actor, $client): Client {
            $lockedClient = $this->lockClientForLifecycle($client);

            if ($lockedClient->merged_into_client_id !== null) {
                throw ValidationException::withMessages([
                    'client_id' => 'Une fiche client fusionnée ne peut pas être restaurée indépendamment de sa fiche cible.',
                ]);
            }

            if ($lockedClient->archived_at === null) {
                return $lockedClient;
            }

            $lockedClient->restoreArchived();
            $this->recordActivity($actor, $lockedClient, 'restored');

            return $lockedClient->refresh();
        }, attempts: 3);
    }
}
