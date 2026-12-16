<?php

namespace App\Domains\Documents\Data;

/**
 * Option de catégorie documentaire exposée aux filtres de consultation.
 */
final readonly class DocumentCategoryOption
{
    public function __construct(
        public int $id,
        public string $code,
        public string $name,
        public bool $isActive,
    ) {}

    public function label(): string
    {
        return $this->isActive ? $this->name : $this->name.' (désactivée)';
    }
}
