<?php

namespace App\Domains\Clients\Models;

use App\Models\User;
use Database\Factories\ClientDuplicateCandidateFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

final class ClientDuplicateCandidate extends Model
{
    /** @use HasFactory<ClientDuplicateCandidateFactory> */
    use HasFactory;

    public const LEVEL_EXACT = 'exact';

    public const LEVEL_STRONG = 'strong';

    public const LEVEL_REVIEW = 'review';

    public const STATUS_OPEN = 'open';

    public const STATUS_DISMISSED = 'dismissed';

    public const STATUS_MERGED = 'merged';

    public const STATUS_STALE = 'stale';

    protected static function newFactory(): ClientDuplicateCandidateFactory
    {
        return ClientDuplicateCandidateFactory::new();
    }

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

    protected $attributes = ['status' => self::STATUS_OPEN];

    protected static function booted(): void
    {
        self::saving(function (self $candidate): void {
            $clientId = $candidate->getAttribute('client_id');
            $candidateClientId = $candidate->getAttribute('candidate_client_id');

            if (! is_numeric($clientId) || ! is_numeric($candidateClientId)) {
                return;
            }

            $clientId = (int) $clientId;
            $candidateClientId = (int) $candidateClientId;

            if ($clientId === $candidateClientId) {
                throw ValidationException::withMessages([
                    'candidate_client_id' => 'Un client ne peut pas être candidat à lui-même.',
                ]);
            }

            $candidate->setAttribute('client_id', min($clientId, $candidateClientId));
            $candidate->setAttribute('candidate_client_id', max($clientId, $candidateClientId));
        });
    }

    protected function casts(): array
    {
        return [
            'score' => 'integer',
            'reasons' => 'array',
            'detected_at' => 'datetime',
            'reviewed_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id');
    }

    /** @return BelongsTo<Client, $this> */
    public function candidate(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'candidate_client_id');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_user_id');
    }
}
