<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Data\DocumentListCriteria;
use App\Domains\Documents\Data\DocumentListItem;
use App\Domains\Documents\Models\Document;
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
    /**
     * @return LengthAwarePaginator<int, DocumentListItem>
     */
    public function read(User $actor, DocumentListCriteria $criteria): LengthAwarePaginator
    {
        if (! $actor->can('documents.documents.view')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à consulter les documents.');
        }

        $query = Document::query()
            ->with('category')
            ->withCount('versions')
            ->withMax('versions', 'version_number');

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
            ->through(function (Document $document): DocumentListItem {
                $latestVersionNumber = $document->getAttribute('versions_max_version_number');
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
                    latestVersionNumber: $latestVersionNumber === null ? null : (int) $latestVersionNumber,
                    createdAt: $this->toDate($document->created_at),
                    updatedAt: $this->toDate($document->updated_at),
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
