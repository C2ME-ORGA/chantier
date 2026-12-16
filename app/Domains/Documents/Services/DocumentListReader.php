<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Data\DocumentExpirationFilter;
use App\Domains\Documents\Data\DocumentListCriteria;
use App\Domains\Documents\Data\DocumentListItem;
use App\Domains\Documents\Models\Document;
use App\Domains\Documents\Models\DocumentVersion;
use App\Models\User;
use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Consultation paginée des documents.
 *
 * Le Reader ne charge jamais les versions complètes : seuls le compteur et le
 * numéro de la dernière version sont agrégés pour éviter les N+1.
 */
final class DocumentListReader
{
    public function __construct(
        private readonly DocumentExpirationService $documentExpiration,
    ) {}

    /**
     * @return LengthAwarePaginator<int, DocumentListItem>
     */
    public function read(User $actor, DocumentListCriteria $criteria): LengthAwarePaginator
    {
        if (! $actor->can('documents.documents.view')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à consulter les documents.');
        }

        $today = $this->documentExpiration->today();
        $query = Document::query()
            ->with(['category', 'latestVersion'])
            ->withCount('versions');

        if ($criteria->clientId !== null) {
            $query->where('client_id', $criteria->clientId);
        }

        if ($criteria->categoryId !== null) {
            $query->where('category_id', $criteria->categoryId);
        }

        if ($criteria->type !== null) {
            $query->where('type', $criteria->type);
        }

        if ($criteria->status !== null) {
            $query->where('status', $criteria->status);
        }

        if ($criteria->expirationFilter !== null) {
            $this->applyExpirationFilter($query, $criteria->expirationFilter, $today);
        }

        if ($criteria->search !== null) {
            $search = '%'.$criteria->search.'%';

            $query->where(function (Builder $query) use ($search): void {
                $query->where('title', 'like', $search)
                    ->orWhere('original_name', 'like', $search)
                    ->orWhere('description', 'like', $search);
            });
        }

        $query->orderBy($criteria->sort, $criteria->direction)
            ->orderBy('id', $criteria->direction);

        return $query
            ->paginate($criteria->perPage)
            ->through(function (Document $document) use ($today): DocumentListItem {
                $latestVersion = $document->latestVersion;
                $category = $document->category;

                return new DocumentListItem(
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
                    versionsCount: (int) $document->getAttribute('versions_count'),
                    latestVersionNumber: $latestVersion instanceof DocumentVersion
                        ? (int) $latestVersion->version_number
                        : null,
                    createdAt: $this->toDate($document->created_at),
                    updatedAt: $this->toDate($document->updated_at),
                    latestVersionExpiresAt: $this->toDate($latestVersion?->expires_at),
                    expirationState: $this->documentExpiration->stateFor($latestVersion?->expires_at, $today),
                );
            });
    }

    /**
     * @param  Builder<Document>  $query
     */
    private function applyExpirationFilter(
        Builder $query,
        DocumentExpirationFilter $filter,
        CarbonImmutable $today,
    ): void {
        $todayDate = $today->toDateString();
        $dueSoonLimit = $this->documentExpiration->dueSoonLimit($today)->toDateString();

        match ($filter) {
            DocumentExpirationFilter::Expired => $query->whereHas(
                'latestVersion',
                static fn (Builder $versionQuery): Builder => $versionQuery
                    ->whereNotNull('expires_at')
                    ->where('expires_at', '<', $todayDate),
            ),
            DocumentExpirationFilter::DueSoon => $query->whereHas(
                'latestVersion',
                static fn (Builder $versionQuery): Builder => $versionQuery
                    ->whereNotNull('expires_at')
                    ->whereBetween('expires_at', [$todayDate, $dueSoonLimit]),
            ),
            DocumentExpirationFilter::Valid => $query->whereHas(
                'latestVersion',
                static fn (Builder $versionQuery): Builder => $versionQuery
                    ->whereNotNull('expires_at')
                    ->where('expires_at', '>', $dueSoonLimit),
            ),
            DocumentExpirationFilter::WithoutExpiration => $query->whereDoesntHave(
                'latestVersion',
                static fn (Builder $versionQuery): Builder => $versionQuery->whereNotNull('expires_at'),
            ),
        };
    }

    private function toDate(mixed $value): ?CarbonImmutable
    {
        return $value instanceof DateTimeInterface
            ? CarbonImmutable::instance($value)
            : null;
    }
}
