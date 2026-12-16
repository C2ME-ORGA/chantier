<?php

namespace App\Domains\Documents\Actions;

use App\Domains\Documents\Models\DocumentCategory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Physically deletes an unreferenced document category.
 *
 * A category referenced by at least one document can never be deleted:
 * historical document metadata must be preserved, so deactivation is the
 * supported path.
 */
final class DeleteDocumentCategory
{
    private const PERMISSION = 'documents.categories.manage';

    public function handle(User $actor, DocumentCategory|int $category): bool
    {
        if (! $actor->can(self::PERMISSION)) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à gérer les catégories documentaires.');
        }

        $categoryId = $category instanceof DocumentCategory ? (int) $category->getKey() : $category;

        return DB::transaction(function () use ($categoryId): bool {
            $locked = DocumentCategory::query()
                ->whereKey($categoryId)
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof DocumentCategory) {
                return false;
            }

            if ($locked->documents()->exists()) {
                throw ValidationException::withMessages([
                    'id' => 'Cette catégorie est utilisée par au moins un document : la suppression est interdite. Désactivez-la pour la retirer de la création de nouveaux documents tout en conservant l’historique.',
                ]);
            }

            return (bool) $locked->delete();
        }, attempts: 3);
    }
}
