<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\Client;
use App\Models\User;

final class ArchiveClient
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, Client $client): bool
    {
        return $this->archiveClientEntity($actor, $client);
    }
}
