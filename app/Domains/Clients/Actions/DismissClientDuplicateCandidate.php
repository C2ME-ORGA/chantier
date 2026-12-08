<?php

namespace App\Domains\Clients\Actions;

use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Domains\Clients\Models\ClientActivityLog;
use App\Domains\Clients\Models\ClientDuplicateCandidate;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records an authorized human decision rejecting a duplicate candidate.
 *
 * The decision only changes the review fields. Detection data is left intact;
 * later detections may refresh it without reopening the dismissed candidate.
 */
final class DismissClientDuplicateCandidate
{
    public const ACTION_DISMISSED = 'duplicate_candidate.dismissed';

    public function handle(User $actor, ClientDuplicateCandidate $candidate): bool
    {
        if (! $actor->can('clients.doublons.dismiss')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à rejeter ce rapprochement de doublons.');
        }

        if (! $candidate->exists) {
            throw ValidationException::withMessages([
                'client_duplicate_candidate_id' => 'Le rapprochement de doublons est introuvable.',
            ]);
        }

        return DB::transaction(function () use ($actor, $candidate): bool {
            $locked = ClientDuplicateCandidate::query()
                ->whereKey($candidate->getKey())
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof ClientDuplicateCandidate) {
                throw ValidationException::withMessages([
                    'client_duplicate_candidate_id' => 'Le rapprochement de doublons est introuvable.',
                ]);
            }

            if ($locked->status === ClientDuplicateCandidateStatus::Dismissed) {
                return false;
            }

            $reviewedAt = now();

            $locked->forceFill([
                'status' => ClientDuplicateCandidateStatus::Dismissed,
                'reviewed_by_user_id' => $actor->getKey(),
                'reviewed_at' => $reviewedAt,
            ])->save();

            ClientActivityLog::create([
                'subject_type' => $locked->getMorphClass(),
                'subject_id' => $locked->getKey(),
                'action' => self::ACTION_DISMISSED,
                'actor_user_id' => $actor->getKey(),
                'occurred_at' => $reviewedAt,
                'context' => [
                    'source' => 'human_decision',
                    'client_id' => (int) $locked->client_id,
                    'candidate_client_id' => (int) $locked->candidate_client_id,
                    'previous_status' => ClientDuplicateCandidateStatus::Open->value,
                    'status' => ClientDuplicateCandidateStatus::Dismissed->value,
                    'score' => $locked->score,
                    'level' => $locked->level,
                    'reviewed_by_user_id' => (int) $actor->getKey(),
                    'reviewed_at' => $reviewedAt->toIso8601String(),
                ],
            ]);

            return true;
        }, attempts: 3);
    }
}
