<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Data\DocumentVersionItem;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Consultation paginée de l'historique des versions d'un document.
 *
 * Les versions sont triées par numéro décroissant, puis par date de création
 * décroissante. Aucune donnée interne de stockage n'est exposée.
 */
final class DocumentVersionHistoryReader
{
    public function __construct(
        private readonly DocumentExpirationService $documentExpiration,
    ) {}

    /**
     * @return ?LengthAwarePaginator<int, DocumentVersionItem>
     */
    public function read(User $actor, int $documentId, int $perPage = 25): ?LengthAwarePaginator
    {
        if (! $actor->can('documents.versions.view')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à consulter l’historique des versions.');
        }

        if (! Document::query()->whereKey($documentId)->exists()) {
            return null;
        }

        $perPage = max(1, min(100, $perPage));
        $today = $this->documentExpiration->today();

        return DocumentVersion::query()
            ->where('document_id', $documentId)
            ->orderByDesc('version_number')
            ->orderByDesc('created_at')
            ->paginate($perPage)
            ->through(function (DocumentVersion $version) use ($today): DocumentVersionItem {
                return new DocumentVersionItem(
                    id: (int) $version->getKey(),
                    versionNumber: (int) $version->version_number,
                    originalName: $version->original_name,
                    mimeType: $version->mime_type,
                    sizeBytes: (int) $version->size_bytes,
                    checksumSha256: $version->checksum_sha256,
                    uploadedByUserId: $version->uploaded_by_user_id === null ? null : (int) $version->uploaded_by_user_id,
                    issuedAt: $this->toDate($version->issued_at),
                    createdAt: $this->toDate($version->created_at),
                    expiresAt: $this->toDate($version->expires_at),
                    expirationState: $this->documentExpiration->stateFor($version->expires_at, $today),
                );
            });
    }

    private function toDate(mixed $value): ?CarbonImmutable
    {
        return $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)
            : null;
    }
}
