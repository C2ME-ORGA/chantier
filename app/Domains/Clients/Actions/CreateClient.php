<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Actions\Concerns\BuildsClientDetails;
use App\Domains\Clients\Models\Client;
use App\Models\User;
use Illuminate\Support\Facades\DB;

final class CreateClient
{
    use BuildsClientDetails;

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, array $data): Client
    {
        $this->authorize($actor, 'clients.clients.create', 'Vous n’êtes pas autorisé à créer un client.');

        $type = $this->clientType($data['type'] ?? null);
        $details = $type === 'company'
            ? $this->companyAttributes($data)
            : $this->individualAttributes($data);

        return DB::transaction(function () use ($type, $details): Client {
            $client = Client::create(['type' => $type]);

            if ($type === 'company') {
                $client->companyDetails()->create($details);
            } else {
                $client->individualDetails()->create($details);
            }

            return $client->refresh();
        });
    }
}
