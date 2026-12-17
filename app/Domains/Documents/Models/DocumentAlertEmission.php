<?php

namespace App\Domains\Documents\Models;

use App\Domains\Documents\Data\DocumentAlertChannel;
use App\Domains\Documents\Data\DocumentAlertEmissionStatus;
use App\Domains\Documents\Data\DocumentAlertType;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Émission persistée d'une alerte d'échéance documentaire.
 *
 * @property int $id
 * @property int $document_id
 * @property int $document_version_id
 * @property DocumentAlertType $alert_type
 * @property int $days_before
 * @property CarbonImmutable $expires_at
 * @property int $user_id
 * @property DocumentAlertChannel $channel
 * @property DocumentAlertEmissionStatus $status
 * @property string|null $claim_token
 * @property CarbonImmutable|null $lease_expires_at
 * @property int $attempts
 * @property string|null $last_error
 * @property CarbonImmutable|null $sent_at
 */
final class DocumentAlertEmission extends Model
{
    protected $fillable = [
        'document_id',
        'document_version_id',
        'alert_type',
        'days_before',
        'expires_at',
        'user_id',
        'channel',
        'status',
        'claim_token',
        'lease_expires_at',
        'attempts',
        'last_error',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'alert_type' => DocumentAlertType::class,
            'days_before' => 'integer',
            'channel' => DocumentAlertChannel::class,
            'status' => DocumentAlertEmissionStatus::class,
            'lease_expires_at' => 'datetime',
            'attempts' => 'integer',
            'sent_at' => 'datetime',
        ];
    }

    /**
     * Conserve un stockage DATE strict (AAAA-MM-JJ), y compris sur SQLite.
     *
     * @return Attribute<CarbonImmutable, string>
     */
    protected function expiresAt(): Attribute
    {
        return Attribute::make(
            get: static fn (mixed $value): CarbonImmutable => CarbonImmutable::parse((string) $value)->startOfDay(),
            set: static fn (mixed $value): string => CarbonImmutable::parse((string) $value)->toDateString(),
        )->withoutObjectCaching();
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }

    /** @return BelongsTo<DocumentVersion, $this> */
    public function documentVersion(): BelongsTo
    {
        return $this->belongsTo(DocumentVersion::class);
    }

    /** @return BelongsTo<User, $this> */
    public function recipient(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }
}
