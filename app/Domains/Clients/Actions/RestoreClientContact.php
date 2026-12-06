<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\ManagesClientArchiveLifecycle;
use App\Domains\Clients\Models\ClientContact;
use App\Models\User;

final class RestoreClientContact
{
    use ManagesClientArchiveLifecycle;

    public function handle(User $actor, ClientContact $contact): bool
    {
        $this->authorize($actor, 'clients.archives.view', 'Vous n’êtes pas autorisé à consulter les archives.');

        return $this->restoreContactEntity($actor, $contact);
    }
}
