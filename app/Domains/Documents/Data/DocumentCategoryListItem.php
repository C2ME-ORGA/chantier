<?php

namespace App\Domains\Documents\Data;

/**
 * Élément de la liste d'administration des catégories documentaires.
 */
final readonly class DocumentCategoryListItem
{
    public function __construct(
        public int $id,
        public string $code,
        public string $name,
        public ?string $description,
        public bool $isActive,
        public int $sortOrder,
        public int $documentsCount,
    ) {}
}
