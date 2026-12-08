<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\ClientContact;
use App\Models\User;

final class ArchiveClientContact
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, ClientContact $contact): bool
    {
        return $this->archiveContactEntity($actor, $contact);
    }
}
