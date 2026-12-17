<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Data\DocumentDetail;
use App\Domains\Documents\Data\DocumentLatestVersion;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Consultation du détail d'un document et de sa dernière version.
 *
 * La dernière version est celle dont le numéro de version est le plus élevé.
 * Aucune donnée interne de stockage n'est exposée.
 */
final class DocumentDetailReader
{
    public function __construct(
        private readonly DocumentExpirationService $documentExpiration,
    ) {}

    public function read(User $actor, int $documentId): ?DocumentDetail
    {
        if (! $actor->can('documents.documents.view')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à consulter les documents.');
        }

        $document = Document::query()
            ->with(['category', 'latestVersion'])
            ->withCount('versions')
            ->find($documentId);

        if (! $document instanceof Document) {
            return null;
        }

        $latestVersion = $document->latestVersion;
        $today = $this->documentExpiration->today();
        $category = $document->category;

        return new DocumentDetail(
            id: (int) $document->getKey(),
            clientId: (int) $document->client_id,
            title: $document->title,
            description: $document->description,
            categoryId: $document->category_id === null ? null : (int) $document->category_id,
            categoryName: $category?->name,
            categoryCode: $category?->code,
            categoryIsActive: $category === null ? null : (bool) $category->is_active,
            type: $document->type,
            status: $document->status,
            originalName: $document->original_name,
            mimeType: $document->mime_type,
            createdByUserId: $document->created_by_user_id === null ? null : (int) $document->created_by_user_id,
            versionsCount: (int) $document->getAttribute('versions_count'),
            latestVersion: $latestVersion instanceof DocumentVersion
                ? $this->latestVersion($latestVersion, $today)
                : null,
            createdAt: $this->toDate($document->created_at),
            updatedAt: $this->toDate($document->updated_at),
        );
    }

    private function latestVersion(DocumentVersion $version, CarbonImmutable $today): DocumentLatestVersion
    {
        return new DocumentLatestVersion(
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
    }

    private function toDate(mixed $value): ?CarbonImmutable
    {
        return $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)
            : null;
    }
}
