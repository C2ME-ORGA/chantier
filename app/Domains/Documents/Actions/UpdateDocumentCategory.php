<?php

namespace App\Domains\Documents\Actions;

use App\Domains\Documents\Actions\Concerns\ValidatesDocumentCategoryInput;
use App\Domains\Documents\Models\DocumentCategory;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Updates a document category while preserving its immutable technical code.
 */
final class UpdateDocumentCategory
{
    use ValidatesDocumentCategoryInput;

    private const PERMISSION = 'documents.categories.manage';

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, DocumentCategory|int $category, array $data): DocumentCategory
    {
        if (! $actor->can(self::PERMISSION)) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à gérer les catégories documentaires.');
        }

        $categoryId = $category instanceof DocumentCategory ? (int) $category->getKey() : $category;

        return DB::transaction(function () use ($categoryId, $data): DocumentCategory {
            $locked = DocumentCategory::query()
                ->whereKey($categoryId)
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof DocumentCategory) {
                throw ValidationException::withMessages([
                    'id' => 'La catégorie documentaire est introuvable.',
                ]);
            }

            $this->assertCodeIsNotChanged($locked, $data);

            $attributes = [];

            if (array_key_exists('name', $data)) {
                $attributes['name'] = $this->categoryName($data['name']);
            }

            if (array_key_exists('description', $data)) {
                $attributes['description'] = $this->categoryDescription($data['description']);
            }

            if (array_key_exists('is_active', $data)) {
                $attributes['is_active'] = $this->categoryBoolean($data['is_active'], 'is_active', true);
            }

            if (array_key_exists('sort_order', $data)) {
                $attributes['sort_order'] = $this->categorySortOrder($data['sort_order']);
            }

            if ($attributes !== []) {
                $locked->fill($attributes);
                $locked->save();
            }

            return $locked->refresh();
        }, attempts: 3);
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function assertCodeIsNotChanged(DocumentCategory $category, array $data): void
    {
        if (! array_key_exists('code', $data)) {
            return;
        }

        $code = is_string($data['code']) ? trim($data['code']) : null;

        if ($code !== $category->code) {
            throw ValidationException::withMessages([
                'code' => 'Le code technique d’une catégorie documentaire ne peut pas être modifié.',
            ]);
        }
    }
}
