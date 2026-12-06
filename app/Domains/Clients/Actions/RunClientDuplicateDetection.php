<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Data\ClientComparisonMode;
use App\Domains\Clients\Data\ClientComparisonProfile;
use App\Domains\Clients\Data\ClientDuplicateCandidatePersistenceResult;
use App\Domains\Clients\Services\ClientDuplicateCandidatePersister;
use App\Domains\Clients\Services\ClientDuplicateDetectionService;
use App\Domains\Clients\Services\ClientDuplicateScoringService;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Authorized orchestration of detection, scoring and candidate persistence.
 *
 * Profiles are supplied by the caller so this action introduces no client
 * loading or N+1 query. It never merges clients.
 */
final class RunClientDuplicateDetection
{
    public function __construct(
        private readonly ClientDuplicateDetectionService $detectionService,
        private readonly ClientDuplicateScoringService $scoringService,
        private readonly ClientDuplicateCandidatePersister $persister,
    ) {}

    /**
     * @param  iterable<ClientComparisonProfile>  $profiles
     */
    public function handle(
        User $actor,
        iterable $profiles,
        ClientComparisonMode $mode = ClientComparisonMode::Active,
    ): ClientDuplicateCandidatePersistenceResult {
        if (! $actor->can('clients.doublons.detect')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à lancer la détection des doublons.');
        }

        if ($mode->includesArchived() && ! $actor->can('clients.archives.view')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à comparer les archives clients.');
        }

        $detection = $this->detectionService->detect($profiles, $mode);
        $scoringResults = (function () use ($detection): iterable {
            foreach ($detection->pairs as $pair) {
                yield $this->scoringService->score($pair);
            }
        })();

        return $this->persister->persist($scoringResults, $actor);
    }
}
