<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Contracts\ClientSummary;
use App\Domains\Clients\Models\Client;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;

/**
 * Implémentation Eloquent du contrat de lecture des résumés clients.
 *
 * Les clients archivés ou fusionnés restent résolus afin qu'un document
 * existant conserve un rattachement lisible. Les recherches de sélection ne
 * proposent en revanche que les clients actifs et non fusionnés.
 */
final class ClientSummaryReader
{
    /**
     * @param  array<int>  $clientIds
     * @return array<int, ClientSummary>
     */
    public function read(User $actor, array $clientIds): array
    {
        $this->authorizeView($actor);

        $ids = array_values(array_unique(array_filter(
            $clientIds,
            static fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return [];
        }

        return Client::withArchived()
            ->with(self::summaryRelations())
            ->whereIn('id', $ids)
            ->get()
            ->mapWithKeys(fn (Client $client): array => [
                (int) $client->getKey() => $this->summary($client),
            ])
            ->all();
    }

    /**
     * Résout les noms d'affichage sans contrôle d'autorisation utilisateur,
     * pour les traitements système planifiés du domaine Documents.
     *
     * @param  array<int>  $clientIds
     * @return array<int, string>
     */
    public function displayNamesForSystem(array $clientIds): array
    {
        $ids = array_values(array_unique(array_filter(
            $clientIds,
            static fn (int $id): bool => $id > 0,
        )));

        if ($ids === []) {
            return [];
        }

        return Client::withArchived()
            ->with(self::summaryRelations())
            ->whereIn('id', $ids)
            ->get()
            ->mapWithKeys(fn (Client $client): array => [
                (int) $client->getKey() => $this->displayName($client),
            ])
            ->all();
    }

    /**
     * @return array<int, ClientSummary>
     */
    public function searchAvailable(User $actor, string $search = '', int $limit = 50): array
    {
        $this->authorizeView($actor);

        $search = trim($search);
        $limit = max(1, min(100, $limit));

        $query = $this->availableQuery()
            ->with(self::summaryRelations());

        if ($search !== '') {
            $like = '%'.$search.'%';

            $query->where(function (Builder $query) use ($like): void {
                $query->where('reference', 'like', $like)
                    ->orWhereHas('companyDetails', static function (Builder $details) use ($like): void {
                        $details->where('legal_name', 'like', $like)
                            ->orWhere('trade_name', 'like', $like);
                    })
                    ->orWhereHas('individualDetails', static function (Builder $details) use ($like): void {
                        $details->where('first_name', 'like', $like)
                            ->orWhere('last_name', 'like', $like);
                    });
            });
        }

        return $query
            ->orderBy('reference')
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->mapWithKeys(fn (Client $client): array => [
                (int) $client->getKey() => $this->summary($client),
            ])
            ->all();
    }

    public function findAvailable(User $actor, int $clientId): ?ClientSummary
    {
        $this->authorizeView($actor);

        if ($clientId < 1) {
            return null;
        }

        $client = $this->availableQuery()
            ->with(self::summaryRelations())
            ->whereKey($clientId)
            ->first();

        return $client instanceof Client ? $this->summary($client) : null;
    }

    /**
     * @return Builder<Client>
     */
    private function availableQuery(): Builder
    {
        return Client::query()
            ->whereNull('merged_into_client_id')
            ->whereNull('merged_at');
    }

    /**
     * @return array<int, string>
     */
    private static function summaryRelations(): array
    {
        return [
            'companyDetails:id,client_id,legal_name,trade_name',
            'individualDetails:id,client_id,first_name,last_name',
        ];
    }

    private function summary(Client $client): ClientSummary
    {
        return new ClientSummary(
            id: (int) $client->getKey(),
            reference: (string) $client->reference,
            displayName: $this->displayName($client),
            type: (string) $client->type,
        );
    }

    private function authorizeView(User $actor): void
    {
        if (! $actor->can('clients.clients.view')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à consulter les clients.');
        }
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
