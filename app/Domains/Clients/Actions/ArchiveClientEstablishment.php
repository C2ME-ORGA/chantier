<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Models\User;

final class ArchiveClientEstablishment
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, ClientEstablishment $establishment): bool
    {
        return $this->archiveEstablishmentEntity($actor, $establishment);
    }
}
