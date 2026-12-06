<?php

namespace App\Domains\Clients\Services;

use App\Domains\Clients\Data\ClientDuplicateCandidatePersistenceError;
use App\Domains\Clients\Data\ClientDuplicateCandidatePersistenceOutcome;
use App\Domains\Clients\Data\ClientDuplicateCandidatePersistenceResult;
use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Data\ClientDuplicateScoringResult;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Models\User;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Throwable;

/**
 * Persists already-computed duplicate scoring results.
 *
 * Each candidate and its journal are atomic. Human decisions are never
 * overwritten by automatic detection.
 */
final class ClientDuplicateCandidatePersister
{
    public const ACTION_CREATED = 'duplicate_candidate.created';

    public const ACTION_REFRESHED = 'duplicate_candidate.refreshed';

    public function __construct(
        private readonly ClientDuplicateCandidateReasonsBuilder $reasonsBuilder,
    ) {}

    /**
     * @param  iterable<ClientDuplicateScoringResult>  $results
     */
    public function persist(iterable $results, User $actor): ClientDuplicateCandidatePersistenceResult
    {
        $created = 0;
        $updated = 0;
        $unchanged = 0;
        $failed = 0;
        $errors = [];

        foreach ($results as $result) {
            try {
                $outcome = $this->persistOne($result, $actor);
            } catch (Throwable $exception) {
                $failed++;
                $errors[] = new ClientDuplicateCandidatePersistenceError(
                    firstClientId: min($result->firstClientId, $result->secondClientId),
                    secondClientId: max($result->firstClientId, $result->secondClientId),
                    message: $exception->getMessage(),
                );

                continue;
            }

            match ($outcome) {
                ClientDuplicateCandidatePersistenceOutcome::Created => $created++,
                ClientDuplicateCandidatePersistenceOutcome::Updated => $updated++,
                ClientDuplicateCandidatePersistenceOutcome::Unchanged => $unchanged++,
                ClientDuplicateCandidatePersistenceOutcome::Failed => $failed++,
            };
        }

        return new ClientDuplicateCandidatePersistenceResult(
            created: $created,
            updated: $updated,
            unchanged: $unchanged,
            failed: $failed,
            errors: $errors,
        );
    }

    private function persistOne(ClientDuplicateScoringResult $result, User $actor): ClientDuplicateCandidatePersistenceOutcome
    {
        $firstClientId = min($result->firstClientId, $result->secondClientId);
        $secondClientId = max($result->firstClientId, $result->secondClientId);

        if ($firstClientId === $secondClientId) {
            throw new InvalidArgumentException('Une paire de doublons ne peut pas contenir deux fois le même client.');
        }

        $level = $result->level->value;
        $score = $result->score;
        $expectedScore = $this->expectedScore($score);
        $reasons = $this->reasonsBuilder->build($result);
        $detectedAt = Carbon::now();
        $attempts = 0;

        while (true) {
            try {
                return DB::transaction(function () use ($firstClientId, $secondClientId, $level, $score, $expectedScore, $reasons, $detectedAt, $actor, $result): ClientDuplicateCandidatePersistenceOutcome {
                    $candidate = ClientDuplicateCandidate::query()
                        ->where('canonical_client_id', $firstClientId)
                        ->where('canonical_candidate_client_id', $secondClientId)
                        ->lockForUpdate()
                        ->first();

                    if (! $candidate instanceof ClientDuplicateCandidate) {
                        $candidate = ClientDuplicateCandidate::create([
                            'client_id' => $firstClientId,
                            'candidate_client_id' => $secondClientId,
                            'level' => $level,
                            'score' => $score,
                            'reasons' => $reasons,
                            'status' => ClientDuplicateCandidateStatus::Open,
                            'detected_at' => $detectedAt,
                        ]);

                        $this->recordCreated($candidate, $actor, $result);

                        return ClientDuplicateCandidatePersistenceOutcome::Created;
                    }

                    $candidateStatus = $candidate->status;

                    $unchanged = $candidate->level === $level
                        && $candidate->score === $expectedScore
                        && $this->reasonsBuilder->areEqual($candidate->reasons, $reasons);

                    $previousLevel = $candidate->level;
                    $previousScore = $candidate->score;
                    $previousReasons = $candidate->reasons ?? [];
                    $previousFusionability = $previousReasons['fusionability'] ?? null;

                    if ($unchanged) {
                        $candidate->forceFill(['detected_at' => $detectedAt])->save();

                        return ClientDuplicateCandidatePersistenceOutcome::Unchanged;
                    }

                    $candidate->forceFill([
                        'level' => $level,
                        'score' => $score,
                        'reasons' => $reasons,
                        'detected_at' => $detectedAt,
                    ])->save();

                    $this->recordRefreshed(
                        candidate: $candidate,
                        actor: $actor,
                        result: $result,
                        previousLevel: $previousLevel,
                        previousScore: $previousScore,
                        previousReasons: $previousReasons,
                        newReasons: $reasons,
                        previousFusionability: $previousFusionability,
                        candidateStatus: $candidateStatus,
                    );

                    return ClientDuplicateCandidatePersistenceOutcome::Updated;
                }, attempts: 3);
            } catch (UniqueConstraintViolationException $exception) {
                $attempts++;

                if ($attempts >= 3) {
                    throw $exception;
                }
            }
        }
    }

    private function recordCreated(ClientDuplicateCandidate $candidate, User $actor, ClientDuplicateScoringResult $result): void
    {
        $this->recordActivity(
            candidate: $candidate,
            actor: $actor,
            action: self::ACTION_CREATED,
            context: [
                'source' => 'duplicate_detection',
                'client_id' => $candidate->client_id,
                'candidate_client_id' => $candidate->candidate_client_id,
                'score' => $this->expectedScore($result->score),
                'level' => $result->level->value,
                'fusionability' => $result->fusionability->value,
                'status' => $candidate->status->value,
            ],
        );
    }

    /**
     * @param  array<string, mixed>  $previousReasons
     * @param  array<string, mixed>  $newReasons
     */
    private function recordRefreshed(
        ClientDuplicateCandidate $candidate,
        User $actor,
        ClientDuplicateScoringResult $result,
        string $previousLevel,
        ?string $previousScore,
        array $previousReasons,
        array $newReasons,
        mixed $previousFusionability,
        ClientDuplicateCandidateStatus $candidateStatus,
    ): void {
        $changedFields = [];
        $expectedScore = $this->expectedScore($result->score);

        if ($previousLevel !== $result->level->value) {
            $changedFields[] = 'level';
        }

        if ($previousScore !== $expectedScore) {
            $changedFields[] = 'score';
        }

        if (! $this->reasonsBuilder->areEqual($previousReasons, $newReasons)) {
            $changedFields[] = 'reasons';
        }

        if ($previousFusionability !== $result->fusionability->value) {
            $changedFields[] = 'fusionability';
        }

        $this->recordActivity(
            candidate: $candidate,
            actor: $actor,
            action: self::ACTION_REFRESHED,
            context: [
                'source' => 'duplicate_detection',
                'client_id' => $candidate->client_id,
                'candidate_client_id' => $candidate->candidate_client_id,
                'previous_score' => $previousScore,
                'score' => $expectedScore,
                'previous_level' => $previousLevel,
                'level' => $result->level->value,
                'previous_fusionability' => $previousFusionability,
                'fusionability' => $result->fusionability->value,
                'changed_fields' => array_values(array_unique($changedFields)),
                'status_preserved' => $candidateStatus->value,
                'review_preserved' => $candidate->reviewed_by_user_id !== null || $candidate->reviewed_at !== null,
            ],
        );
    }

    private function expectedScore(int $score): string
    {
        return number_format($score, 4, '.', '');
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function recordActivity(
        ClientDuplicateCandidate $candidate,
        User $actor,
        string $action,
        array $context,
    ): void {
        ClientActivityLog::create([
            'subject_type' => $candidate->getMorphClass(),
            'subject_id' => $candidate->getKey(),
            'action' => $action,
            'actor_user_id' => $actor->getKey(),
            'occurred_at' => Carbon::now(),
            'context' => $context,
        ]);
    }
}
