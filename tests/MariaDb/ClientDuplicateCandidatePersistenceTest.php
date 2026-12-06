<?php

use App\Domains\Clients\Data\ClientDuplicateFusionability;
use App\Domains\Clients\Data\ClientDuplicateLevel;
use App\Domains\Clients\Data\ClientDuplicateScoringResult;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Domains\Clients\Services\ClientDuplicateCandidatePersister;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;

test('persiste un candidat idempotent et unique sur le moteur configuré', function (): void {
    $first = Client::factory()->create(['type' => 'company']);
    $second = Client::factory()->create(['type' => 'company']);
    $actor = User::factory()->create();

    $result = new ClientDuplicateScoringResult(
        firstClientId: $first->id,
        secondClientId: $second->id,
        score: 75,
        level: ClientDuplicateLevel::Probable,
        contributions: [],
        retainedSignals: [],
        ignoredSignals: [],
        incompatibilities: [],
        fusionability: ClientDuplicateFusionability::EligibleForReview,
        blockingReasons: [],
        explanations: [],
    );

    $persister = app(ClientDuplicateCandidatePersister::class);
    $firstOutcome = $persister->persist([$result], $actor);
    $secondOutcome = $persister->persist([$result], $actor);

    expect($firstOutcome->created)->toBe(1)
        ->and($secondOutcome->unchanged)->toBe(1)
        ->and(ClientDuplicateCandidate::query()->count())->toBe(1);

    expect(fn () => DB::table('client_duplicate_candidates')->insert([
        'client_id' => $second->id,
        'candidate_client_id' => $first->id,
        'level' => 'probable',
        'score' => 75,
        'status' => 'open',
        'detected_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]))->toThrow(QueryException::class);
});
