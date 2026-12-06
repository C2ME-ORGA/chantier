<?php

use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Data\ClientDuplicateComparedValue;
use App\Domains\Clients\Data\ClientDuplicateFusionability;
use App\Domains\Clients\Data\ClientDuplicateIncompatibility;
use App\Domains\Clients\Data\ClientDuplicateLevel;
use App\Domains\Clients\Data\ClientDuplicateScoreContribution;
use App\Domains\Clients\Data\ClientDuplicateScoreFamily;
use App\Domains\Clients\Data\ClientDuplicateScoringResult;
use App\Domains\Clients\Data\ClientDuplicateSignal;
use App\Domains\Clients\Data\ClientDuplicateSignalCategory;
use App\Domains\Clients\Data\ClientDuplicateSignalReference;
use App\Domains\Clients\Data\ClientDuplicateSignalStrength;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Domains\Clients\Services\ClientDuplicateCandidatePersister;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;

function candidatePersistenceSignal(string $code, int $leftClientId, int $rightClientId): ClientDuplicateSignal
{
    return new ClientDuplicateSignal(
        code: $code,
        category: ClientDuplicateSignalCategory::CompanyName,
        description: $code,
        strength: ClientDuplicateSignalStrength::Strong,
        left: new ClientDuplicateSignalReference($leftClientId, 'client', $leftClientId, 'client', $leftClientId),
        right: new ClientDuplicateSignalReference($rightClientId, 'client', $rightClientId, 'client', $rightClientId),
        values: [
            new ClientDuplicateComparedValue('legal_name', 'Ancienne', 'ancienne', 'Ancienne', 'ancienne'),
        ],
    );
}

function candidatePersistenceResult(int $firstClientId, int $secondClientId, array $overrides = []): ClientDuplicateScoringResult
{
    $values = array_replace([
        'firstClientId' => $firstClientId,
        'secondClientId' => $secondClientId,
        'score' => 80,
        'level' => ClientDuplicateLevel::Probable,
        'contributions' => [],
        'retainedSignals' => [],
        'ignoredSignals' => [],
        'incompatibilities' => [],
        'fusionability' => ClientDuplicateFusionability::EligibleForReview,
        'blockingReasons' => [],
        'explanations' => [],
    ], $overrides);

    $values['firstClientId'] = $firstClientId;
    $values['secondClientId'] = $secondClientId;

    return new ClientDuplicateScoringResult(...$values);
}

function candidatePersistenceClients(): array
{
    $first = Client::factory()->create(['type' => 'company']);
    $second = Client::factory()->create(['type' => 'company']);

    return [$first, $second];
}

it('crée un candidat canonique avec les données de scoring et journalise la création', function (): void {
    [$first, $second] = candidatePersistenceClients();
    $actor = User::factory()->create();
    $lowId = min($first->id, $second->id);
    $highId = max($first->id, $second->id);
    $signal = candidatePersistenceSignal('company_name.legal_name.same', $lowId, $highId);
    $incompatibility = new ClientDuplicateIncompatibility(
        code: 'distinct_known_siren',
        description: 'SIREN différents.',
        left: new ClientDuplicateSignalReference($lowId, 'client', $lowId, 'client', $lowId),
        right: new ClientDuplicateSignalReference($highId, 'client', $highId, 'client', $highId),
        values: [],
    );

    $result = candidatePersistenceResult($highId, $lowId, [
        'score' => 88,
        'level' => ClientDuplicateLevel::Probable,
        'retainedSignals' => [$signal],
        'incompatibilities' => [$incompatibility],
        'fusionability' => ClientDuplicateFusionability::Blocked,
        'blockingReasons' => ['SIREN différents.'],
        'explanations' => [
            'Score de ressemblance : 88/100 (Probable).',
            'Fusion bloquée : SIREN différents.',
        ],
    ]);

    $outcome = app(ClientDuplicateCandidatePersister::class)->persist([$result], $actor);

    expect($outcome->created)->toBe(1)
        ->and($outcome->updated)->toBe(0)
        ->and($outcome->unchanged)->toBe(0)
        ->and($outcome->failed)->toBe(0)
        ->and($outcome->processed())->toBe(1);

    $candidate = ClientDuplicateCandidate::query()->sole();

    expect($candidate->client_id)->toBe($lowId)
        ->and($candidate->candidate_client_id)->toBe($highId)
        ->and($candidate->level)->toBe('probable')
        ->and((int) $candidate->score)->toBe(88)
        ->and($candidate->status)->toBe(ClientDuplicateCandidateStatus::Open)
        ->and($candidate->reviewed_by_user_id)->toBeNull()
        ->and($candidate->reviewed_at)->toBeNull()
        ->and($candidate->detected_at)->not->toBeNull()
        ->and($candidate->reasons)->toHaveKeys([
            'schema_version',
            'fusionability',
            'blocking_reasons',
            'explanations',
            'contributions',
            'retained_signals',
            'ignored_signals',
            'incompatibilities',
        ])
        ->and($candidate->reasons)->not->toHaveKey('score')
        ->and($candidate->reasons)->not->toHaveKey('level')
        ->and($candidate->reasons['fusionability'])->toBe('blocked')
        ->and($candidate->reasons['explanations'])->not->toContain('Score de ressemblance : 88/100 (Probable).');

    $log = ClientActivityLog::query()->sole();

    expect($log->action)->toBe(ClientDuplicateCandidatePersister::ACTION_CREATED)
        ->and($log->subject_type)->toBe(ClientDuplicateCandidate::class)
        ->and($log->subject_id)->toBe($candidate->id)
        ->and($log->actor_user_id)->toBe($actor->id)
        ->and($log->context['source'])->toBe('duplicate_detection');
});

it('reste idempotent et actualise detected_at sans journaliser une détection identique', function (): void {
    [$first, $second] = candidatePersistenceClients();
    $actor = User::factory()->create();
    $signalA = candidatePersistenceSignal('company_name.legal_name.same', $first->id, $second->id);
    $signalB = candidatePersistenceSignal('trade_name.same', $first->id, $second->id);
    $contributionA = new ClientDuplicateScoreContribution(
        family: ClientDuplicateScoreFamily::CompanyName,
        rawScore: 25,
        score: 25,
        cap: 45,
        includedSignalCodes: ['company_name.legal_name.same'],
        ignoredSignalCodes: [],
        explanation: 'Entreprise A',
    );
    $contributionB = new ClientDuplicateScoreContribution(
        family: ClientDuplicateScoreFamily::Email,
        rawScore: 15,
        score: 15,
        cap: 15,
        includedSignalCodes: ['email.same'],
        ignoredSignalCodes: [],
        explanation: 'Entreprise B',
    );
    $incompatibilityA = new ClientDuplicateIncompatibility(
        code: 'code_a',
        description: 'Incompatibilité A',
        left: new ClientDuplicateSignalReference($first->id, 'client', $first->id, 'client', $first->id),
        right: new ClientDuplicateSignalReference($second->id, 'client', $second->id, 'client', $second->id),
        values: [],
    );
    $incompatibilityB = new ClientDuplicateIncompatibility(
        code: 'code_b',
        description: 'Incompatibilité B',
        left: new ClientDuplicateSignalReference($first->id, 'client', $first->id, 'client', $first->id),
        right: new ClientDuplicateSignalReference($second->id, 'client', $second->id, 'client', $second->id),
        values: [],
    );

    $firstResult = candidatePersistenceResult($first->id, $second->id, [
        'retainedSignals' => [$signalA, $signalB],
        'contributions' => [$contributionA, $contributionB],
        'incompatibilities' => [$incompatibilityA, $incompatibilityB],
        'fusionability' => ClientDuplicateFusionability::Blocked,
        'blockingReasons' => ['Incompatibilité A', 'Incompatibilité B'],
        'explanations' => ['Explication B', 'Explication A'],
    ]);
    $secondResult = candidatePersistenceResult($first->id, $second->id, [
        'retainedSignals' => [$signalB, $signalA],
        'contributions' => [$contributionB, $contributionA],
        'incompatibilities' => [$incompatibilityB, $incompatibilityA],
        'fusionability' => ClientDuplicateFusionability::Blocked,
        'blockingReasons' => ['Incompatibilité B', 'Incompatibilité A'],
        'explanations' => ['Explication A', 'Explication B'],
    ]);

    $persister = app(ClientDuplicateCandidatePersister::class);
    $firstOutcome = $persister->persist([$firstResult], $actor);
    $candidate = ClientDuplicateCandidate::query()->sole();
    $firstDetectedAt = $candidate->detected_at;

    $this->travel(1)->minutes();

    $secondOutcome = $persister->persist([$secondResult], $actor);
    $candidate->refresh();

    expect($firstOutcome->created)->toBe(1)
        ->and($secondOutcome->created)->toBe(0)
        ->and($secondOutcome->updated)->toBe(0)
        ->and($secondOutcome->unchanged)->toBe(1)
        ->and(ClientDuplicateCandidate::query()->count())->toBe(1)
        ->and(ClientActivityLog::query()->count())->toBe(1)
        ->and($candidate->detected_at->greaterThan($firstDetectedAt))->toBeTrue();
});

it('retrouve la même paire quel que soit son sens de détection', function (): void {
    [$first, $second] = candidatePersistenceClients();
    $actor = User::factory()->create();
    $persister = app(ClientDuplicateCandidatePersister::class);

    $firstOutcome = $persister->persist([
        candidatePersistenceResult($first->id, $second->id, ['score' => 70]),
    ], $actor);

    $secondOutcome = $persister->persist([
        candidatePersistenceResult($second->id, $first->id, ['score' => 70]),
    ], $actor);

    expect($firstOutcome->created)->toBe(1)
        ->and($secondOutcome->unchanged)->toBe(1)
        ->and(ClientDuplicateCandidate::query()->count())->toBe(1);
});

it('actualise un score NULL historique sans le confondre avec zéro', function (): void {
    [$first, $second] = candidatePersistenceClients();
    $actor = User::factory()->create();
    $persister = app(ClientDuplicateCandidatePersister::class);
    $result = candidatePersistenceResult($first->id, $second->id, ['score' => 80]);

    $persister->persist([$result], $actor);
    $candidate = ClientDuplicateCandidate::query()->sole();
    DB::table('client_duplicate_candidates')->where('id', $candidate->id)->update(['score' => null]);

    $outcome = $persister->persist([$result], $actor);
    $candidate->refresh();

    $refreshed = ClientActivityLog::query()
        ->where('action', ClientDuplicateCandidatePersister::ACTION_REFRESHED)
        ->sole();

    expect($outcome->updated)->toBe(1)
        ->and($candidate->score)->toBe('80.0000')
        ->and($refreshed->context['previous_score'])->toBeNull()
        ->and($refreshed->context['changed_fields'])->toContain('score');
});

it('actualise un score fractionnaire historique sans le tronquer dans le journal', function (): void {
    [$first, $second] = candidatePersistenceClients();
    $actor = User::factory()->create();
    $persister = app(ClientDuplicateCandidatePersister::class);
    $result = candidatePersistenceResult($first->id, $second->id, ['score' => 88]);

    $persister->persist([$result], $actor);
    $candidate = ClientDuplicateCandidate::query()->sole();
    DB::table('client_duplicate_candidates')->where('id', $candidate->id)->update(['score' => 88.1234]);

    $outcome = $persister->persist([$result], $actor);
    $candidate->refresh();

    $refreshed = ClientActivityLog::query()
        ->where('action', ClientDuplicateCandidatePersister::ACTION_REFRESHED)
        ->sole();

    expect($outcome->updated)->toBe(1)
        ->and($candidate->score)->toBe('88.0000')
        ->and($refreshed->context['previous_score'])->toBe('88.1234')
        ->and($refreshed->context['changed_fields'])->toContain('score');
});

it('actualise et journalise une modification isolée d’une référence', function (): void {
    [$first, $second] = candidatePersistenceClients();
    $actor = User::factory()->create();
    $persister = app(ClientDuplicateCandidatePersister::class);

    $signalFor = static function (int $recordId) use ($first, $second): ClientDuplicateSignal {
        return new ClientDuplicateSignal(
            code: 'company_name.legal_name.same',
            category: ClientDuplicateSignalCategory::CompanyName,
            description: 'Référence modifiée',
            strength: ClientDuplicateSignalStrength::Strong,
            left: new ClientDuplicateSignalReference($first->id, 'client_establishment', $recordId, 'client', $first->id),
            right: new ClientDuplicateSignalReference($second->id, 'client_establishment', 1000, 'client', $second->id),
            values: [
                new ClientDuplicateComparedValue('legal_name', 'Ancienne', 'ancienne', 'Ancienne', 'ancienne'),
            ],
        );
    };

    $persister->persist([
        candidatePersistenceResult($first->id, $second->id, [
            'retainedSignals' => [$signalFor(100)],
        ]),
    ], $actor);

    $this->travel(1)->minutes();

    $outcome = $persister->persist([
        candidatePersistenceResult($first->id, $second->id, [
            'retainedSignals' => [$signalFor(101)],
        ]),
    ], $actor);

    $candidate = ClientDuplicateCandidate::query()->sole();
    $refreshed = ClientActivityLog::query()
        ->where('action', ClientDuplicateCandidatePersister::ACTION_REFRESHED)
        ->sole();

    expect($outcome->updated)->toBe(1)
        ->and($candidate->reasons['retained_signals'][0]['left']['record_id'])->toBe(101)
        ->and($refreshed->context['changed_fields'])->toContain('reasons');
});

it('actualise les données techniques sans réouvrir une décision humaine', function (): void {
    [$first, $second] = candidatePersistenceClients();
    $actor = User::factory()->create();
    $reviewer = User::factory()->create();
    $persister = app(ClientDuplicateCandidatePersister::class);

    $persister->persist([
        candidatePersistenceResult($first->id, $second->id, [
            'score' => 60,
            'level' => ClientDuplicateLevel::Possible,
        ]),
    ], $actor);

    $candidate = ClientDuplicateCandidate::query()->sole();
    $candidate->forceFill([
        'status' => ClientDuplicateCandidateStatus::Dismissed,
        'reviewed_by_user_id' => $reviewer->id,
        'reviewed_at' => now(),
    ])->save();

    $reviewedAt = $candidate->reviewed_at;
    $this->travel(1)->minutes();

    $outcome = $persister->persist([
        candidatePersistenceResult($first->id, $second->id, [
            'score' => 80,
            'level' => ClientDuplicateLevel::Probable,
            'retainedSignals' => [
                candidatePersistenceSignal('company_name.legal_name.same', $first->id, $second->id),
            ],
        ]),
    ], $actor);

    $candidate->refresh();

    expect($outcome->updated)->toBe(1)
        ->and($outcome->created)->toBe(0)
        ->and($candidate->status)->toBe(ClientDuplicateCandidateStatus::Dismissed)
        ->and($candidate->reviewed_by_user_id)->toBe($reviewer->id)
        ->and($candidate->reviewed_at->equalTo($reviewedAt))->toBeTrue()
        ->and((int) $candidate->score)->toBe(80)
        ->and($candidate->level)->toBe('probable')
        ->and(ClientActivityLog::query()->where('action', ClientDuplicateCandidatePersister::ACTION_CREATED)->count())->toBe(1)
        ->and(ClientActivityLog::query()->where('action', ClientDuplicateCandidatePersister::ACTION_REFRESHED)->count())->toBe(1);

    $refreshed = ClientActivityLog::query()
        ->where('action', ClientDuplicateCandidatePersister::ACTION_REFRESHED)
        ->sole();

    expect($refreshed->context['status_preserved'])->toBe('dismissed')
        ->and($refreshed->context['review_preserved'])->toBeTrue()
        ->and($refreshed->context['changed_fields'])->toContain('score', 'level', 'reasons');
});

it('isole une erreur de candidat sans bloquer les candidats suivants', function (): void {
    [$first, $second] = candidatePersistenceClients();
    $actor = User::factory()->create();
    $persister = app(ClientDuplicateCandidatePersister::class);

    $outcome = $persister->persist([
        candidatePersistenceResult($first->id, $first->id),
        candidatePersistenceResult($first->id, $second->id),
    ], $actor);

    expect($outcome->failed)->toBe(1)
        ->and($outcome->created)->toBe(1)
        ->and($outcome->errors)->toHaveCount(1)
        ->and($outcome->errors[0]->firstClientId)->toBe($first->id)
        ->and($outcome->errors[0]->secondClientId)->toBe($first->id)
        ->and(ClientDuplicateCandidate::query()->count())->toBe(1);
});

it('annule le candidat si la journalisation échoue', function (): void {
    [$first, $second] = candidatePersistenceClients();
    $actor = User::factory()->create();
    $eventName = 'eloquent.creating: '.ClientActivityLog::class;
    $lowId = min($first->id, $second->id);

    Event::listen($eventName, function (ClientActivityLog $log) use ($lowId): void {
        if (($log->context['client_id'] ?? null) === $lowId) {
            throw new RuntimeException('Journal indisponible.');
        }
    });

    try {
        $outcome = app(ClientDuplicateCandidatePersister::class)->persist([
            candidatePersistenceResult($first->id, $second->id),
        ], $actor);
    } finally {
        Event::forget($eventName);
    }

    expect($outcome->failed)->toBe(1)
        ->and($outcome->errors[0]->message)->toContain('Journal indisponible.')
        ->and(ClientDuplicateCandidate::query()->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('conserve les anciennes données si la journalisation échoue lors d’une actualisation', function (): void {
    [$first, $second] = candidatePersistenceClients();
    $actor = User::factory()->create();
    $persister = app(ClientDuplicateCandidatePersister::class);

    $persister->persist([
        candidatePersistenceResult($first->id, $second->id, [
            'score' => 60,
            'level' => ClientDuplicateLevel::Possible,
        ]),
    ], $actor);

    $candidate = ClientDuplicateCandidate::query()->sole();
    $oldScore = $candidate->score;
    $oldLevel = $candidate->level;
    $oldReasons = $candidate->reasons;
    $oldDetectedAt = $candidate->detected_at;
    $eventName = 'eloquent.creating: '.ClientActivityLog::class;
    $lowId = min($first->id, $second->id);

    Event::listen($eventName, function (ClientActivityLog $log) use ($lowId): void {
        if (($log->context['client_id'] ?? null) === $lowId) {
            throw new RuntimeException('Journal indisponible.');
        }
    });

    try {
        $outcome = $persister->persist([
            candidatePersistenceResult($first->id, $second->id, [
                'score' => 80,
                'level' => ClientDuplicateLevel::Probable,
            ]),
        ], $actor);
    } finally {
        Event::forget($eventName);
    }

    $candidate->refresh();

    expect($outcome->failed)->toBe(1)
        ->and($candidate->score)->toBe($oldScore)
        ->and($candidate->level)->toBe($oldLevel)
        ->and($candidate->reasons)->toEqual($oldReasons)
        ->and($candidate->detected_at->equalTo($oldDetectedAt))->toBeTrue()
        ->and(ClientActivityLog::query()->where('action', ClientDuplicateCandidatePersister::ACTION_REFRESHED)->count())->toBe(0)
        ->and(ClientActivityLog::query()->count())->toBe(1);
});

it('relit et actualise une ligne gagnante après une collision d’unicité', function (): void {
    [$first, $second] = candidatePersistenceClients();
    $actor = User::factory()->create();
    $persister = app(ClientDuplicateCandidatePersister::class);

    $winner = ClientDuplicateCandidate::create([
        'client_id' => min($first->id, $second->id),
        'candidate_client_id' => max($first->id, $second->id),
        'level' => 'possible',
        'score' => 60,
        'reasons' => [],
        'status' => ClientDuplicateCandidateStatus::Open,
        'detected_at' => now(),
    ]);

    $hideWinnerOnce = true;
    ClientDuplicateCandidate::addGlobalScope(
        'hide_winner_once_for_collision_test',
        function (Builder $query) use (&$hideWinnerOnce): void {
            if (! $hideWinnerOnce) {
                return;
            }

            $hideWinnerOnce = false;
            $query->whereRaw('1 = 0');
        },
    );

    $outcome = $persister->persist([
        candidatePersistenceResult($first->id, $second->id, ['score' => 80]),
    ], $actor);

    $winner->refresh();
    $refreshed = ClientActivityLog::query()
        ->where('action', ClientDuplicateCandidatePersister::ACTION_REFRESHED)
        ->sole();

    expect($outcome->updated)->toBe(1)
        ->and($outcome->created)->toBe(0)
        ->and($outcome->failed)->toBe(0)
        ->and(ClientDuplicateCandidate::query()->count())->toBe(1)
        ->and($winner->score)->toBe('80.0000')
        ->and($refreshed->subject_id)->toBe($winner->id);
});

it('refuse un statut inconnu sans le masquer silencieusement', function (): void {
    [$first, $second] = candidatePersistenceClients();
    $actor = User::factory()->create();
    $persister = app(ClientDuplicateCandidatePersister::class);

    $persister->persist([
        candidatePersistenceResult($first->id, $second->id, ['score' => 60]),
    ], $actor);

    $candidate = ClientDuplicateCandidate::query()->sole();
    DB::table('client_duplicate_candidates')->where('id', $candidate->id)->update(['status' => 'merged']);

    expect(fn () => $candidate->refresh()->status)
        ->toThrow(UnexpectedValueException::class, 'Statut de candidat doublon invalide : merged.');

    $outcome = $persister->persist([
        candidatePersistenceResult($first->id, $second->id, ['score' => 80]),
    ], $actor);

    $rawStatus = DB::table('client_duplicate_candidates')->where('id', $candidate->id)->value('status');

    expect($outcome->failed)->toBe(1)
        ->and($outcome->errors[0]->message)->toContain('Statut de candidat doublon invalide : merged.')
        ->and($rawStatus)->toBe('merged')
        ->and(ClientActivityLog::query()->where('action', ClientDuplicateCandidatePersister::ACTION_REFRESHED)->count())->toBe(0);
});
