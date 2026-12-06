<?php

use App\Domains\Clients\Actions\DismissClientDuplicateCandidate;
use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Data\ClientDuplicateFusionability;
use App\Domains\Clients\Data\ClientDuplicateLevel;
use App\Domains\Clients\Data\ClientDuplicateScoringResult;
use App\Domains\Clients\Models\Client;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientAddress;
use App\Domains\Clients\Models\ClientContact;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Domains\Clients\Models\ClientEstablishment;
use App\Domains\Clients\Services\ClientDuplicateCandidatePersister;
use App\Models\User;
use Database\Seeders\RbacCatalogSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Validation\ValidationException;

beforeEach(function (): void {
    $this->seed(RbacCatalogSeeder::class);
});

function dismissCandidateDirector(): User
{
    $user = User::factory()->create();
    $user->assignRole('DIR');

    return $user;
}

function dismissCandidateAdmin(): User
{
    $user = User::factory()->create();
    $user->assignRole('ADM');

    return $user;
}

/**
 * @return array{0: Client, 1: Client}
 */
function dismissCandidateClients(): array
{
    return [
        Client::factory()->create(['type' => 'company']),
        Client::factory()->create(['type' => 'company']),
    ];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function dismissCandidateRecord(Client $first, Client $second, array $overrides = []): ClientDuplicateCandidate
{
    $firstId = min((int) $first->getKey(), (int) $second->getKey());
    $secondId = max((int) $first->getKey(), (int) $second->getKey());

    return ClientDuplicateCandidate::create(array_replace([
        'client_id' => $firstId,
        'candidate_client_id' => $secondId,
        'level' => 'probable',
        'score' => 80,
        'reasons' => [
            'schema_version' => 1,
            'fusionability' => 'eligible_for_review',
            'blocking_reasons' => [],
            'explanations' => ['Score de ressemblance : 80/100 (Probable).'],
            'contributions' => [],
            'retained_signals' => [
                [
                    'code' => 'company_name.legal_name.same',
                    'left' => ['client_id' => $firstId, 'record_id' => $firstId],
                    'right' => ['client_id' => $secondId, 'record_id' => $secondId],
                ],
            ],
            'ignored_signals' => [],
            'incompatibilities' => [],
        ],
        'status' => ClientDuplicateCandidateStatus::Open,
        'detected_at' => now(),
    ], $overrides));
}

function dismissCandidateScoringResult(int $firstClientId, int $secondClientId, int $score): ClientDuplicateScoringResult
{
    return new ClientDuplicateScoringResult(
        firstClientId: $firstClientId,
        secondClientId: $secondClientId,
        score: $score,
        level: ClientDuplicateLevel::Probable,
        contributions: [],
        retainedSignals: [],
        ignoredSignals: [],
        incompatibilities: [],
        fusionability: ClientDuplicateFusionability::EligibleForReview,
        blockingReasons: [],
        explanations: [],
    );
}

it('rejette un candidat ouvert pour un utilisateur DIR autorisé', function (): void {
    $expectedReviewedAt = $this->freezeSecond();
    $actor = dismissCandidateDirector();
    [$first, $second] = dismissCandidateClients();
    $candidate = dismissCandidateRecord($first, $second);

    $result = app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate);

    $candidate->refresh();

    expect($result)->toBeTrue()
        ->and($candidate->status)->toBe(ClientDuplicateCandidateStatus::Dismissed)
        ->and($candidate->reviewed_by_user_id)->toBe($actor->id)
        ->and($candidate->reviewed_at->equalTo($expectedReviewedAt))->toBeTrue()
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(1);
});

it('journalise la décision humaine avec le contexte attendu', function (): void {
    $expectedReviewedAt = $this->freezeSecond();
    $actor = dismissCandidateDirector();
    [$first, $second] = dismissCandidateClients();
    $candidate = dismissCandidateRecord($first, $second);

    app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate);

    $log = ClientActivityLog::query()->sole();

    expect($log->subject_type)->toBe(ClientDuplicateCandidate::class)
        ->and($log->subject_id)->toBe($candidate->id)
        ->and($log->action)->toBe(DismissClientDuplicateCandidate::ACTION_DISMISSED)
        ->and($log->actor_user_id)->toBe($actor->id)
        ->and($log->occurred_at->equalTo($expectedReviewedAt))->toBeTrue()
        ->and($log->context)->toBe([
            'source' => 'human_decision',
            'client_id' => $candidate->client_id,
            'candidate_client_id' => $candidate->candidate_client_id,
            'previous_status' => 'open',
            'status' => 'dismissed',
            'score' => '80.0000',
            'level' => 'probable',
            'reviewed_by_user_id' => $actor->id,
            'reviewed_at' => $expectedReviewedAt->toIso8601String(),
        ]);
});

it('conserve strictement les données techniques du candidat', function (): void {
    $actor = dismissCandidateDirector();
    [$first, $second] = dismissCandidateClients();
    $candidate = dismissCandidateRecord($first, $second, [
        'score' => 72.5,
        'level' => 'possible',
        'detected_at' => now()->subDay(),
    ]);
    $score = $candidate->score;
    $level = $candidate->level;
    $reasons = $candidate->reasons;
    $detectedAt = $candidate->detected_at;
    $clientId = $candidate->client_id;
    $candidateClientId = $candidate->candidate_client_id;

    app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate);

    $candidate->refresh();

    expect($candidate->score)->toBe($score)
        ->and($candidate->level)->toBe($level)
        ->and($candidate->reasons)->toEqual($reasons)
        ->and($candidate->detected_at->equalTo($detectedAt))->toBeTrue()
        ->and($candidate->client_id)->toBe($clientId)
        ->and($candidate->candidate_client_id)->toBe($candidateClientId);
});

it('ne modifie aucun client ni aucune donnée rattachée', function (): void {
    $actor = dismissCandidateDirector();
    [$first, $second] = dismissCandidateClients();
    $first->companyDetails()->create(['legal_name' => 'Client Doublon CHAN-52']);
    $establishment = ClientEstablishment::factory()->for($first)->create();
    $contact = ClientContact::factory()->forEstablishment($establishment->id)->create();
    $address = ClientAddress::factory()->forEstablishment($establishment->id)->create();
    $candidate = dismissCandidateRecord($first, $second);

    $clientSnapshot = Client::withArchived()->findOrFail($first->id)->getAttributes();
    $companySnapshot = $first->companyDetails()->firstOrFail()->getAttributes();
    $establishmentSnapshot = $establishment->fresh()->getAttributes();
    $contactSnapshot = $contact->fresh()->getAttributes();
    $addressSnapshot = $address->fresh()->getAttributes();

    app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate);

    expect(Client::withArchived()->findOrFail($first->id)->getAttributes())->toEqual($clientSnapshot)
        ->and($first->companyDetails()->firstOrFail()->getAttributes())->toEqual($companySnapshot)
        ->and($establishment->fresh()->getAttributes())->toEqual($establishmentSnapshot)
        ->and($contact->fresh()->getAttributes())->toEqual($contactSnapshot)
        ->and($address->fresh()->getAttributes())->toEqual($addressSnapshot)
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(1);
});

it('retourne false et ne journalise rien pour un candidat déjà rejeté', function (): void {
    $actor = dismissCandidateDirector();
    [$first, $second] = dismissCandidateClients();
    $candidate = dismissCandidateRecord($first, $second);
    $action = app(DismissClientDuplicateCandidate::class);

    expect($action->handle($actor, $candidate))->toBeTrue();

    $candidate->refresh();
    $reviewedAt = $candidate->reviewed_at;
    $reviewedBy = $candidate->reviewed_by_user_id;

    expect($action->handle($actor, $candidate))->toBeFalse();

    $candidate->refresh();

    expect($candidate->reviewed_at->equalTo($reviewedAt))->toBeTrue()
        ->and($candidate->reviewed_by_user_id)->toBe($reviewedBy)
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(1);
});

it('ne laisse pas un second utilisateur écraser le premier décideur', function (): void {
    $firstActor = dismissCandidateDirector();
    $secondActor = dismissCandidateDirector();
    [$first, $second] = dismissCandidateClients();
    $candidate = dismissCandidateRecord($first, $second);
    $action = app(DismissClientDuplicateCandidate::class);

    expect($action->handle($firstActor, $candidate))->toBeTrue();

    $candidate->refresh();
    $reviewedAt = $candidate->reviewed_at;

    $this->travel(1)->minutes();

    expect($action->handle($secondActor, $candidate))->toBeFalse();

    $candidate->refresh();

    expect($candidate->reviewed_by_user_id)->toBe($firstActor->id)
        ->and($candidate->reviewed_at->equalTo($reviewedAt))->toBeTrue()
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(1)
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->sole()->actor_user_id)->toBe($firstActor->id);
});

it('refuse un administrateur sans la permission de rejet', function (): void {
    $actor = dismissCandidateAdmin();
    [$first, $second] = dismissCandidateClients();
    $candidate = dismissCandidateRecord($first, $second);

    expect(fn () => app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate))
        ->toThrow(AuthorizationException::class, 'Vous n’êtes pas autorisé à rejeter ce rapprochement de doublons.');

    $candidate->refresh();

    expect($candidate->status)->toBe(ClientDuplicateCandidateStatus::Open)
        ->and($candidate->reviewed_by_user_id)->toBeNull()
        ->and($candidate->reviewed_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('refuse un utilisateur sans permission', function (): void {
    $actor = User::factory()->create();
    [$first, $second] = dismissCandidateClients();
    $candidate = dismissCandidateRecord($first, $second);

    expect(fn () => app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate))
        ->toThrow(AuthorizationException::class);

    $candidate->refresh();

    expect($candidate->status)->toBe(ClientDuplicateCandidateStatus::Open)
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('refuse un candidat non persisté', function (): void {
    $actor = dismissCandidateDirector();
    [$first, $second] = dismissCandidateClients();
    $candidate = new ClientDuplicateCandidate([
        'client_id' => $first->id,
        'candidate_client_id' => $second->id,
        'level' => 'probable',
        'score' => 80,
        'reasons' => [],
        'status' => ClientDuplicateCandidateStatus::Open,
        'detected_at' => now(),
    ]);

    expect(fn () => app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate))
        ->toThrow(ValidationException::class);

    expect($candidate->exists)->toBeFalse()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('refuse un candidat introuvable en base', function (): void {
    $actor = dismissCandidateDirector();
    [$first, $second] = dismissCandidateClients();
    $candidate = dismissCandidateRecord($first, $second);
    $candidateId = $candidate->id;

    DB::table('client_duplicate_candidates')->where('id', $candidateId)->delete();

    expect(fn () => app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate))
        ->toThrow(ValidationException::class);

    expect(ClientActivityLog::query()->count())->toBe(0);
});

it('refuse un statut inconnu avec une exception explicite', function (): void {
    $actor = dismissCandidateDirector();
    [$first, $second] = dismissCandidateClients();
    $candidate = dismissCandidateRecord($first, $second);

    DB::table('client_duplicate_candidates')->where('id', $candidate->id)->update(['status' => 'merged']);

    expect(fn () => app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate))
        ->toThrow(UnexpectedValueException::class, 'Statut de candidat doublon invalide : merged.');

    expect(DB::table('client_duplicate_candidates')->where('id', $candidate->id)->value('status'))->toBe('merged')
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('annule le rejet si le journal ne peut pas être créé', function (): void {
    $actor = dismissCandidateDirector();
    [$first, $second] = dismissCandidateClients();
    $candidate = dismissCandidateRecord($first, $second);
    $eventName = 'eloquent.creating: '.ClientActivityLog::class;

    Event::listen($eventName, function (): void {
        throw new RuntimeException('Journal indisponible.');
    });

    try {
        expect(fn () => app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate))
            ->toThrow(RuntimeException::class, 'Journal indisponible.');
    } finally {
        Event::forget($eventName);
    }

    $candidate->refresh();

    expect($candidate->status)->toBe(ClientDuplicateCandidateStatus::Open)
        ->and($candidate->reviewed_by_user_id)->toBeNull()
        ->and($candidate->reviewed_at)->toBeNull()
        ->and(ClientActivityLog::query()->count())->toBe(0);
});

it('actualise les données techniques lors d’une détection ultérieure sans réouvrir le candidat rejeté', function (): void {
    $actor = dismissCandidateDirector();
    [$first, $second] = dismissCandidateClients();
    $persister = app(ClientDuplicateCandidatePersister::class);

    $persister->persist([
        dismissCandidateScoringResult($first->id, $second->id, 80),
    ], $actor);

    $candidate = ClientDuplicateCandidate::query()->sole();
    $firstDetectedAt = $candidate->detected_at;

    app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate);
    $candidate->refresh();

    $reviewedAt = $candidate->reviewed_at;
    $reviewedBy = $candidate->reviewed_by_user_id;

    $this->travel(1)->minutes();

    $outcome = $persister->persist([
        dismissCandidateScoringResult($first->id, $second->id, 90),
    ], $actor);

    $candidate->refresh();
    $refreshed = ClientActivityLog::query()
        ->where('action', ClientDuplicateCandidatePersister::ACTION_REFRESHED)
        ->sole();

    expect($outcome->updated)->toBe(1)
        ->and($candidate->status)->toBe(ClientDuplicateCandidateStatus::Dismissed)
        ->and($candidate->reviewed_by_user_id)->toBe($reviewedBy)
        ->and($candidate->reviewed_at->equalTo($reviewedAt))->toBeTrue()
        ->and((int) $candidate->score)->toBe(90)
        ->and($candidate->detected_at->greaterThan($firstDetectedAt))->toBeTrue()
        ->and($refreshed->context['status_preserved'])->toBe('dismissed')
        ->and($refreshed->context['review_preserved'])->toBeTrue();
});

it('ne rejette qu’une seule fois avec deux instances du même candidat', function (): void {
    $actor = dismissCandidateDirector();
    [$first, $second] = dismissCandidateClients();
    $candidate = dismissCandidateRecord($first, $second);
    $firstInstance = ClientDuplicateCandidate::query()->findOrFail($candidate->id);
    $secondInstance = ClientDuplicateCandidate::query()->findOrFail($candidate->id);
    $action = app(DismissClientDuplicateCandidate::class);

    expect($action->handle($actor, $firstInstance))->toBeTrue()
        ->and($action->handle($actor, $secondInstance))->toBeFalse()
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(1);
});

it('rejette un candidat dont un client est fusionné sans modifier les clients', function (): void {
    $actor = dismissCandidateDirector();
    [$first, $second] = dismissCandidateClients();
    $target = Client::factory()->create(['type' => 'company']);

    $second->forceFill([
        'merged_into_client_id' => $target->getKey(),
        'merged_at' => now(),
    ])->save();

    $candidate = dismissCandidateRecord($first, $second);
    $secondSnapshot = $second->fresh()->getAttributes();
    $targetSnapshot = $target->fresh()->getAttributes();

    expect(app(DismissClientDuplicateCandidate::class)->handle($actor, $candidate))->toBeTrue();

    $candidate->refresh();

    expect($candidate->status)->toBe(ClientDuplicateCandidateStatus::Dismissed)
        ->and($second->fresh()->getAttributes())->toEqual($secondSnapshot)
        ->and($target->fresh()->getAttributes())->toEqual($targetSnapshot)
        ->and(ClientActivityLog::query()->where('action', DismissClientDuplicateCandidate::ACTION_DISMISSED)->count())->toBe(1);
});
