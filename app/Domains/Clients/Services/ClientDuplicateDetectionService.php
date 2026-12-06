<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientComparisonMode;
use App\Domains\Clients\Data\ClientComparisonProfile;
use App\Domains\Clients\Data\ClientDuplicateDetectionResult;

/**
 * Pure in-memory duplicate detection orchestration.
 *
 * The caller builds comparison profiles and remains responsible for the
 * archives permission. This service performs no database access and persists
 * nothing.
 */
final class ClientDuplicateDetectionService
{
    public function __construct(
        private readonly ClientDuplicateCandidateSelector $selector,
        private readonly ClientDuplicateSignalAnalyzer $analyzer,
    ) {}

    /**
     * @param  iterable<ClientComparisonProfile>  $profiles
     */
    public function detect(
        iterable $profiles,
        ClientComparisonMode $mode = ClientComparisonMode::Active,
    ): ClientDuplicateDetectionResult {
        $profilesById = [];

        foreach ($profiles as $profile) {
            if ($profile->isMerged()) {
                continue;
            }

            if (! $mode->includesArchived() && $profile->isArchived()) {
                continue;
            }

            $profilesById[$profile->clientId] ??= $profile;
        }

        ksort($profilesById);

        $preselections = $this->selector->select($profilesById);
        $pairs = [];
        $pairsWithIncompatibilities = 0;

        foreach ($preselections as $preselection) {
            $pair = $this->analyzer->analyze($preselection);

            if (! $pair->hasSignals()) {
                continue;
            }

            $pairs[] = $pair;

            if ($pair->hasIncompatibilities()) {
                $pairsWithIncompatibilities++;
            }
        }

        return new ClientDuplicateDetectionResult(
            examinedClients: count($profilesById),
            preselectedPairs: count($preselections),
            pairsWithSignals: count($pairs),
            pairsWithIncompatibilities: $pairsWithIncompatibilities,
            pairs: $pairs,
        );
    }
}
