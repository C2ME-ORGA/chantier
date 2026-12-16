<?php

namespace App\Domains\Documents\Data;

use InvalidArgumentException;

/**
 * Critères de consultation paginée des documents.
 *
 * Les valeurs de tri et de direction sont fermées : un appelant ne peut pas
 * injecter un nom de colonne arbitraire. Les valeurs de pagination hors bornes
 * sont ramenées dans l'intervalle [1, 100].
 */
final readonly class DocumentListCriteria
{
    public ?int $clientId;

    public ?int $categoryId;

    public ?string $type;

    public ?string $status;

    public ?DocumentExpirationFilter $expirationFilter;

    public ?string $search;

    /** @var 'created_at'|'title'|'status' */
    public string $sort;

    /** @var 'asc'|'desc' */
    public string $direction;

    public int $perPage;

    public function __construct(
        ?int $clientId = null,
        ?string $type = null,
        ?string $status = null,
        ?string $search = null,
        string $sort = 'created_at',
        string $direction = 'desc',
        int $perPage = 25,
        ?int $categoryId = null,
        ?DocumentExpirationFilter $expirationFilter = null,
    ) {
        if ($clientId !== null && $clientId < 1) {
            throw new InvalidArgumentException('L’identifiant du client doit être un entier strictement positif.');
        }

        if ($categoryId !== null && $categoryId < 1) {
            throw new InvalidArgumentException('L’identifiant de la catégorie doit être un entier strictement positif.');
        }

        $type = $type === null ? null : trim($type);
        $search = $search === null ? null : trim($search);

        $status = $status === null ? null : match (trim($status)) {
            '' => null,
            'draft' => 'draft',
            'active' => 'active',
            'archived' => 'archived',
            default => throw new InvalidArgumentException('Le statut de document demandé est invalide.'),
        };

        $sort = match (trim($sort)) {
            'created_at' => 'created_at',
            'title' => 'title',
            'status' => 'status',
            default => throw new InvalidArgumentException('Le tri demandé est invalide.'),
        };

        $direction = match (strtolower(trim($direction))) {
            'asc' => 'asc',
            'desc' => 'desc',
            default => throw new InvalidArgumentException('Le sens de tri demandé est invalide.'),
        };

        if ($search !== null && mb_strlen($search) > 255) {
            throw new InvalidArgumentException('La recherche ne peut pas dépasser 255 caractères.');
        }

        $this->clientId = $clientId;
        $this->categoryId = $categoryId;
        $this->type = $type === '' ? null : $type;
        $this->status = $status;
        $this->expirationFilter = $expirationFilter;
        $this->search = $search === '' ? null : $search;
        $this->sort = $sort;
        $this->direction = $direction;
        $this->perPage = max(1, min(100, $perPage));
    }
}
