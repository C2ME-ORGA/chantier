<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\ClientAddress;
use App\Models\User;

final class RestoreClientAddress
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, ClientAddress $address): bool
    {
        $this->authorize($actor, 'clients.archives.view', 'Vous n’êtes pas autorisé à consulter les archives.');

        return $this->restoreAddressEntity($actor, $address);
    }
}
