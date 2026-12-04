<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ArchiveClientEstablishment
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, Client $client, int $establishmentId): ClientEstablishment
    {
        $this->authorize($actor, 'clients.clients.archive', 'Vous n’êtes pas autorisé à archiver les établissements de ce client.');

        return DB::transaction(function () use ($actor, $client, $establishmentId): ClientEstablishment {
            $lockedClient = $this->lockClientForLifecycle($client);
            $lockedClient->assertIsActive();

            $establishment = $this->lockEstablishmentForLifecycle($lockedClient, $establishmentId);

            if ($establishment->archived_at !== null) {
                return $establishment;
            }

            $establishment->archive();
            $this->recordActivity($actor, $establishment, 'archived', [
                'client_id' => $lockedClient->getKey(),
            ]);

            return $establishment->refresh();
        }, attempts: 3);
    }
}
