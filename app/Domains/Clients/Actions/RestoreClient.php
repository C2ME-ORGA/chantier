<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\Client;
use App\Models\User;

final class RestoreClient
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, Client $client): bool
    {
        $this->authorize($actor, 'clients.archives.view', 'Vous n’êtes pas autorisé à consulter les archives.');

        return $this->restoreClientEntity($actor, $client);
    }
}
