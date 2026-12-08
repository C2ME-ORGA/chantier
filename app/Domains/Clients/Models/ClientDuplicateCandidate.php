<?php

namespace App\Domains\Clients\Models;

use App\Domains\Clients\Data\ClientDuplicateCandidateStatus;
use App\Models\User;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use UnexpectedValueException;

/**
 * @property Carbon $detected_at
 * @property Carbon|null $reviewed_at
 * @property string|null $score
 * @property array<string, mixed>|null $reasons
 * @property ClientDuplicateCandidateStatus $status
 */
final class ClientDuplicateCandidate extends Model
{
    protected $fillable = [
        'client_id',
        'candidate_client_id',
        'level',
        'score',
        'reasons',
        'status',
        'detected_at',
        'reviewed_by_user_id',
        'reviewed_at',
    ];

    protected static function booted(): void
    {
        self::saving(function (self $candidate): void {
            $clientIdAttribute = $candidate->getAttribute('client_id');
            $candidateClientIdAttribute = $candidate->getAttribute('candidate_client_id');

            if ($clientIdAttribute === null || $candidateClientIdAttribute === null) {
                return;
            }

            $clientId = (int) $clientIdAttribute;
            $candidateClientId = (int) $candidateClientIdAttribute;

            if ($clientId === $candidateClientId) {
                throw ValidationException::withMessages([
                    'candidate_client_id' => 'Un client ne peut pas être candidat de lui-même.',
                ]);
            }

            if ($clientId > $candidateClientId) {
                $candidate->setAttribute('client_id', $candidateClientId);
                $candidate->setAttribute('candidate_client_id', $clientId);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'score' => 'decimal:4',
            'reasons' => 'array',
            'detected_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    /**
     * @return Attribute<ClientDuplicateCandidateStatus, string>
     */
    protected function status(): Attribute
    {
        return Attribute::make(
            get: static function (mixed $value): ClientDuplicateCandidateStatus {
                if ($value === null) {
                    throw new UnexpectedValueException('Statut de candidat doublon invalide : null.');
                }

                $status = ClientDuplicateCandidateStatus::tryFrom((string) $value);

                if ($status === null) {
                    throw new UnexpectedValueException(sprintf(
                        'Statut de candidat doublon invalide : %s.',
                        (string) $value,
                    ));
                }

                return $status;
            },
            set: static function (mixed $value): string {
                if ($value === null) {
                    throw new UnexpectedValueException('Statut de candidat doublon invalide : null.');
                }

                if ($value instanceof ClientDuplicateCandidateStatus) {
                    return $value->value;
                }

                $status = ClientDuplicateCandidateStatus::tryFrom((string) $value);

                if ($status === null) {
                    throw new UnexpectedValueException(sprintf(
                        'Statut de candidat doublon invalide : %s.',
                        (string) $value,
                    ));
                }

                return $status->value;
            },
        );
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo('App\\Domains\\Clients\\Models\\Client');
    }

    /** @return BelongsTo<Client, $this> */
    public function candidateClient(): BelongsTo
    {
        return $this->belongsTo(
            'App\\Domains\\Clients\\Models\\Client',
            'candidate_client_id',
        );
    }

    /** @return BelongsTo<User, $this> */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
