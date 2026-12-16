<?php

namespace App\Domains\Documents\Data;

use Carbon\CarbonImmutable;

/**
 * Métadonnées de détail d'un document et de sa dernière version.
 *
 * Aucune donnée interne de stockage n'est exposée à l'interface.
 */
final readonly class DocumentDetail
{
    public function __construct(
        public int $id,
        public int $clientId,
        public string $title,
        public ?string $description,
        public ?int $categoryId,
        public ?string $categoryName,
        public ?string $categoryCode,
        public ?bool $categoryIsActive,
        public string $type,
        public string $status,
        public string $originalName,
        public string $mimeType,
        public ?int $createdByUserId,
        public int $versionsCount,
        public ?DocumentLatestVersion $latestVersion,
        public ?CarbonImmutable $createdAt,
        public ?CarbonImmutable $updatedAt,
    ) {}
}
