<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\ClientAddress;
use App\Models\User;

final class ArchiveClientAddress
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, ClientAddress $address): bool
    {
        return $this->archiveAddressEntity($actor, $address);
    }
}
