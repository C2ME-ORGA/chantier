<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Data\DocumentCategoryListCriteria;
use App\Domains\Documents\Data\DocumentCategoryListItem;
use App\Domains\Documents\Models\DocumentCategory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;

/**
 * Consultation paginée des catégories documentaires pour l'administration.
 */
final class DocumentCategoryListReader
{
    private const PERMISSION = 'documents.categories.manage';

    /**
     * @return LengthAwarePaginator<int, DocumentCategoryListItem>
     */
    public function read(User $actor, DocumentCategoryListCriteria $criteria): LengthAwarePaginator
    {
        if (! $actor->can(self::PERMISSION)) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à gérer les catégories documentaires.');
        }

        $query = DocumentCategory::query()->withCount('documents');

        if ($criteria->status === 'active') {
            $query->where('is_active', true);
        } elseif ($criteria->status === 'inactive') {
            $query->where('is_active', false);
        }

        if ($criteria->search !== null) {
            $search = '%'.$criteria->search.'%';

            $query->where(function (Builder $query) use ($search): void {
                $query->where('code', 'like', $search)
                    ->orWhere('name', 'like', $search)
                    ->orWhere('description', 'like', $search);
            });
        }

        $query->orderBy($criteria->sort, $criteria->direction);

        if ($criteria->sort !== 'name') {
            $query->orderBy('name');
        }

        $query->orderBy('id');

        return $query
            ->paginate($criteria->perPage)
            ->through(static fn (DocumentCategory $category): DocumentCategoryListItem => new DocumentCategoryListItem(
                id: (int) $category->getKey(),
                code: (string) $category->code,
                name: (string) $category->name,
                description: $category->description,
                isActive: (bool) $category->is_active,
                sortOrder: (int) $category->sort_order,
                documentsCount: (int) $category->getAttribute('documents_count'),
            ));
    }
}
