<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientContact;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class ArchiveClientContact
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, Client $client, int $contactId): ClientContact
    {
        $this->authorize($actor, 'clients.contacts.archive', 'Vous n’êtes pas autorisé à archiver les contacts de ce client.');

        return DB::transaction(function () use ($actor, $client, $contactId): ClientContact {
            $lockedClient = $this->lockClientForLifecycle($client);
            $lockedClient->assertIsActive();

            $contact = $this->lockContactForLifecycle($lockedClient, $contactId);
            $contact->assertParentIsActive();

            if ($contact->archived_at !== null) {
                return $contact;
            }

            $contact->archive();
            $this->recordActivity($actor, $contact, 'archived', [
                'client_id' => $lockedClient->getKey(),
                'client_establishment_id' => $contact->client_establishment_id,
            ]);

            return $contact->refresh();
        }, attempts: 3);
    }
}
