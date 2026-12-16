<?php

namespace App\Domains\Documents\Services;

use App\Domains\Documents\Data\DocumentCategoryOption;
use App\Domains\Documents\Models\DocumentCategory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Référentiel des catégories proposées au filtrage de la liste documentaire.
 *
 * Les catégories désactivées restent exposées pour retrouver les documents
 * historiques ; leur libellé les distingue explicitement.
 */
final class DocumentCategoryReferenceReader
{
    /**
     * @return list<DocumentCategoryOption>
     */
    public function consultationOptions(User $actor): array
    {
        if (! $actor->can('documents.documents.view') && ! $actor->can('documents.categories.manage')) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à consulter les catégories documentaires.');
        }

        $options = [];

        foreach (DocumentCategory::query()->orderBy('sort_order')->orderBy('name')->orderBy('id')->get() as $category) {
            $options[] = new DocumentCategoryOption(
                id: (int) $category->getKey(),
                code: (string) $category->code,
                name: (string) $category->name,
                isActive: (bool) $category->is_active,
            );
        }

        return $options;
    }
}
