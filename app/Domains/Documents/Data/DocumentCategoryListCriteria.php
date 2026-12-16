<?php

namespace App\Domains\Documents\Data;

use InvalidArgumentException;

/**
 * Critères de consultation de l'administration des catégories documentaires.
 */
final readonly class DocumentCategoryListCriteria
{
    public ?string $search;

    /** @var 'active'|'inactive'|null */
    public ?string $status;

    /** @var 'code'|'name'|'is_active'|'sort_order'|'documents_count' */
    public string $sort;

    /** @var 'asc'|'desc' */
    public string $direction;

    public int $perPage;

    public function __construct(
        ?string $search = null,
        ?string $status = null,
        string $sort = 'sort_order',
        string $direction = 'asc',
        int $perPage = 25,
    ) {
        $search = $search === null ? null : trim($search);

        if ($search !== null && mb_strlen($search) > 255) {
            throw new InvalidArgumentException('La recherche ne peut pas dépasser 255 caractères.');
        }

        $status = $status === null ? null : trim($status);
        $status = match ($status) {
            null, '' => null,
            'active' => 'active',
            'inactive' => 'inactive',
            default => throw new InvalidArgumentException('Le statut de catégorie demandé est invalide.'),
        };

        $sort = match (trim($sort)) {
            'code', 'name', 'is_active', 'sort_order', 'documents_count' => trim($sort),
            default => throw new InvalidArgumentException('Le tri demandé est invalide.'),
        };

        $direction = match (strtolower(trim($direction))) {
            'asc' => 'asc',
            'desc' => 'desc',
            default => throw new InvalidArgumentException('Le sens de tri demandé est invalide.'),
        };

        $this->search = $search === '' ? null : $search;
        $this->status = $status;
        $this->sort = $sort;
        $this->direction = $direction;
        $this->perPage = max(1, min(100, $perPage));
    }
}
