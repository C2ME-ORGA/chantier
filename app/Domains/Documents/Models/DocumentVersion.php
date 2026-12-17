<?php

namespace App\Domains\Documents\Models;

use App\Domains\Documents\Services\DocumentExpirationService;
use Carbon\CarbonImmutable;
use Database\Factories\DocumentVersionFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $original_name
 * @property int $version_number
 * @property int $size_bytes
 * @property Carbon|null $issued_at
 * @property CarbonImmutable|null $expires_at
 */
final class DocumentVersion extends Model
{
    /** @use HasFactory<DocumentVersionFactory> */
    use HasFactory;

    protected static function newFactory(): DocumentVersionFactory
    {
        return DocumentVersionFactory::new();
    }

    protected $fillable = [
        'document_id',
        'original_name',
        'version_number',
        'storage_name',
        'storage_path',
        'mime_type',
        'size_bytes',
        'checksum_sha256',
        'storage_operation_id',
        'uploaded_by_user_id',
        'issued_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'size_bytes' => 'integer',
            'issued_at' => 'datetime',
        ];
    }

    /**
     * Conserve un stockage DATE strict (AAAA-MM-JJ) y compris sur SQLite.
     *
     * @return Attribute<CarbonImmutable|null, string|null>
     */
    protected function expiresAt(): Attribute
    {
        return Attribute::make(
            get: static function (mixed $value): ?CarbonImmutable {
                if ($value === null || $value === '') {
                    return null;
                }

                return CarbonImmutable::parse((string) $value)->startOfDay();
            },
            set: static fn (mixed $value): ?string => app(DocumentExpirationService::class)
                ->parseDate($value)
                ?->format('Y-m-d'),
        )->withoutObjectCaching();
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
