<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ArchiveClient
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, Client $client): Client
    {
        $this->authorize($actor, 'clients.clients.archive', 'Vous n’êtes pas autorisé à archiver ce client.');

        return DB::transaction(function () use ($actor, $client): Client {
            $lockedClient = $this->lockClientForLifecycle($client);

            if ($lockedClient->merged_into_client_id !== null) {
                throw ValidationException::withMessages([
                    'client_id' => 'Une fiche client fusionnée ne peut pas être archivée une nouvelle fois.',
                ]);
            }

            if ($lockedClient->archived_at !== null) {
                return $lockedClient;
            }

            $lockedClient->archive();
            $this->recordActivity($actor, $lockedClient, 'archived');

            return $lockedClient->refresh();
        }, attempts: 3);
    }
}
