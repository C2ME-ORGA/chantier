<?php

namespace App\Domains\Documents\Models;

use Database\Factories\DocumentVersionFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property string $original_name
 * @property int $version_number
 * @property int $size_bytes
 * @property Carbon|null $issued_at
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
    ];

    protected function casts(): array
    {
        return [
            'version_number' => 'integer',
            'size_bytes' => 'integer',
            'issued_at' => 'datetime',
        ];
    }

    /** @return BelongsTo<Document, $this> */
    public function document(): BelongsTo
    {
        return $this->belongsTo(Document::class);
    }
}
