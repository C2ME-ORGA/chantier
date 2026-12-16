<?php

namespace App\Domains\Documents\Actions;

use App\Domains\Documents\Actions\Concerns\ValidatesDocumentCategoryInput;
use App\Domains\Documents\Models\DocumentCategory;
use App\Domains\Documents\Services\DocumentCategoryCodeGenerator;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates a document category and generates its stable technical code.
 */
final class CreateDocumentCategory
{
    use ValidatesDocumentCategoryInput;

    private const PERMISSION = 'documents.categories.manage';

    private const MAX_CODE_ATTEMPTS = 5;

    public function __construct(
        private readonly DocumentCategoryCodeGenerator $codeGenerator,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function handle(User $actor, array $data): DocumentCategory
    {
        if (! $actor->can(self::PERMISSION)) {
            throw new AuthorizationException('Vous n’êtes pas autorisé à gérer les catégories documentaires.');
        }

        $name = $this->categoryName($data['name'] ?? null);

        $attributes = [
            'name' => $name,
            'description' => $this->categoryDescription($data['description'] ?? null),
            'is_active' => $this->categoryBoolean($data['is_active'] ?? null, 'is_active', true),
            'sort_order' => $this->categorySortOrder($data['sort_order'] ?? null, 0),
        ];

        $reservedCodes = [];

        for ($attempt = 1; $attempt <= self::MAX_CODE_ATTEMPTS; $attempt++) {
            $code = $this->codeGenerator->generate($name, $reservedCodes);
            $reservedCodes[] = $code;

            try {
                return DB::transaction(
                    fn (): DocumentCategory => DocumentCategory::create([
                        'code' => $code,
                    ] + $attributes),
                );
            } catch (QueryException $exception) {
                if (! $this->isCodeUniqueViolation($exception)) {
                    throw $exception;
                }
            }
        }

        throw ValidationException::withMessages([
            'code' => 'Le code technique de la catégorie documentaire n’a pas pu être généré de manière unique après plusieurs tentatives. Réessayez.',
        ]);
    }

    private function isCodeUniqueViolation(QueryException $exception): bool
    {
        $sqlState = $exception->errorInfo[0] ?? $exception->getCode();

        if ((string) $sqlState !== '23000') {
            return false;
        }

        return str_contains($exception->getMessage(), 'document_categories_code_unique')
            || str_contains($exception->getMessage(), 'document_categories.code');
    }
}
