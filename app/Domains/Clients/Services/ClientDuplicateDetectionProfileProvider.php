<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientComparisonMode;
use App\Domains\Clients\Data\ClientComparisonProfile;
use App\Domains\Clients\Models\Client;

/**
 * Builds the comparison profiles consumed by RunClientDuplicateDetection.
 *
 * The provider never checks permissions: the caller chooses the mode and the
 * detection action re-checks the archives permission before consuming the
 * generator. Merged clients are excluded because the profile builder refuses
 * to compare them and the detection engine skips them anyway.
 */
final class ClientDuplicateDetectionProfileProvider
{
    public function __construct(
        private readonly ClientComparisonProfileBuilder $profileBuilder,
    ) {}

    /**
     * @return iterable<ClientComparisonProfile>
     */
    public function profiles(ClientComparisonMode $mode = ClientComparisonMode::Active): iterable
    {
        $query = $mode->includesArchived() ? Client::withArchived() : Client::query();

        $query
            ->whereNull('merged_into_client_id')
            ->whereNull('merged_at');

        foreach ($query->lazyById(200) as $client) {
            yield $this->profileBuilder->build($client, $mode);
        }
    }
}
