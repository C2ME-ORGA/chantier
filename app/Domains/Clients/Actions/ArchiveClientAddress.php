<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientAddress;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ArchiveClientAddress
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, Client $client, int $addressId): ClientAddress
    {
        $this->authorize($actor, 'clients.clients.archive', 'Vous n’êtes pas autorisé à archiver les adresses de ce client.');

        return DB::transaction(function () use ($actor, $client, $addressId): ClientAddress {
            $lockedClient = $this->lockClientForLifecycle($client);
            $lockedClient->assertIsActive();

            $address = $this->lockAddressForLifecycle($lockedClient, $addressId);
            $address->assertParentIsActive();

            if ($address->archived_at !== null) {
                return $address;
            }

            $address->archive();
            $this->recordActivity($actor, $address, 'archived', [
                'client_id' => $lockedClient->getKey(),
                'client_establishment_id' => $address->client_establishment_id,
            ]);

            return $address->refresh();
        }, attempts: 3);
    }
}
