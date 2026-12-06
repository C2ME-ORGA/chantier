<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;

final class RestoreClientEstablishment
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, ClientEstablishment $establishment): bool
    {
        $this->authorize($actor, 'clients.archives.view', 'Vous n’êtes pas autorisé à consulter les archives.');

        return $this->restoreEstablishmentEntity($actor, $establishment);
    }
}
