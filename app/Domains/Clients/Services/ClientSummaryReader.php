<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Contracts\ClientSummary;
use App\Domains\Clients\Models\Client;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Implémentation Eloquent du contrat de lecture des résumés clients.
 *
 * Les clients archivés ou fusionnés restent résolus afin qu'un document
 * existant conserve un rattachement lisible.
 */
final class ClientSummaryReader
{
    /**
     * @param  array<int>  $clientIds
     * @return array<int, ClientSummary>
     */
    public function read(User $actor, array $clientIds): array
    {
        if (! $actor->can('clients.clients.view')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à consulter les clients.');
        }

        $ids = array_values(array_unique(array_filter(
            $clientIds,
            static fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return [];
        }

        return Client::withArchived()
            ->with([
                'companyDetails:id,client_id,legal_name,trade_name',
                'individualDetails:id,client_id,first_name,last_name',
            ])
            ->whereIn('id', $ids)
            ->get()
            ->mapWithKeys(function (Client $client): array {
                $summary = new ClientSummary(
                    id: (int) $client->getKey(),
                    reference: (string) $client->reference,
                    displayName: $this->displayName($client),
                    type: (string) $client->type,
                );

                return [(int) $client->getKey() => $summary];
            })
            ->all();
    }

    private function displayName(Client $client): string
    {
        if ($client->type === 'company') {
            $legalName = trim((string) $client->companyDetails?->legal_name);

            if ($legalName !== '') {
                return $legalName;
            }

            $tradeName = trim((string) $client->companyDetails?->trade_name);

            return $tradeName !== '' ? $tradeName : 'Entreprise sans nom';
        }

        if ($client->type === 'individual') {
            $name = trim(sprintf(
                '%s %s',
                (string) $client->individualDetails?->first_name,
                (string) $client->individualDetails?->last_name,
            ));

            return $name !== '' ? $name : 'Particulier sans nom';
        }

        return 'Client sans nom';
    }
}
