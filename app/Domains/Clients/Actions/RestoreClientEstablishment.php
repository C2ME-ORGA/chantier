<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class RestoreClientEstablishment
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, Client $client, int $establishmentId): ClientEstablishment
    {
        $this->authorize($actor, 'clients.clients.restore', 'Vous n’êtes pas autorisé à restaurer les établissements de ce client.');

        return DB::transaction(function () use ($actor, $client, $establishmentId): ClientEstablishment {
            $lockedClient = $this->lockClientForLifecycle($client);
            $lockedClient->assertIsActive();

            $establishment = $this->lockEstablishmentForLifecycle($lockedClient, $establishmentId);

            if ($establishment->archived_at === null) {
                return $establishment;
            }

            $establishment->restoreArchived();
            $this->recordActivity($actor, $establishment, 'restored', [
                'client_id' => $lockedClient->getKey(),
            ]);

            return $establishment->refresh();
        }, attempts: 3);
    }
}
