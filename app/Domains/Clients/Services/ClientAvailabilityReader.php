<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Models\Client;

/**
 * Internal Eloquent implementation of the client availability read contract.
 *
 * The active global scope excludes archived clients. Merged clients are
 * archived by the merge lifecycle; the merge columns are also checked
 * explicitly so an inconsistent archive state cannot report them available.
 */
final class ClientAvailabilityReader
{
    public function isAvailable(int $clientId): bool
    {
        if ($clientId <= 0) {
            return false;
        }

        return Client::query()
            ->whereKey($clientId)
            ->whereNull('merged_into_client_id')
            ->whereNull('merged_at')
            ->exists();
    }

    /**
     * Locks the client row and re-checks its availability in the current transaction.
     */
    public function lockAvailable(int $clientId): bool
    {
        if ($clientId <= 0) {
            return false;
        }

        $client = Client::withArchived()
            ->whereKey($clientId)
            ->lockForUpdate()
            ->first();

        return $client instanceof Client
            && $client->archived_at === null
            && $client->merged_into_client_id === null
            && $client->merged_at === null;
    }
}
